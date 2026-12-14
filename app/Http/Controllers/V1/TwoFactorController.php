<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Opt-in two-factor login for master operators. Setup -> confirm (returns recovery codes once) -> from then on
 * POST /api/login answers {two_factor_required: true} and the login finishes at /api/v1/two-factor/challenge.
 */
class TwoFactorController extends Controller
{
    public const PENDING = 'two_factor_pending';

    public function setup(Request $request, AuditLogger $audit)
    {
        $user = $request->user();
        if ($user->two_factor_confirmed_at) {
            return response()->json(['message' => 'Two-factor login is already on. Turn it off first.'], 409);
        }
        $secret = Totp::generateSecret();
        $user->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_recovery_codes' => null])->save();
        $audit->record('auth.two_factor_setup_started', $user);

        return response()->json(['secret' => $secret, 'otpauth_uri' => Totp::uri($secret, $user->email ?: $user->name)],
            200, ['Cache-Control' => 'no-store']);
    }

    public function confirm(Request $request, AuditLogger $audit)
    {
        $user = $request->user();
        if (! $user->two_factor_secret || $user->two_factor_confirmed_at) {
            return response()->json(['message' => 'Start the setup first.'], 409);
        }
        if (Totp::verify(decrypt($user->two_factor_secret), (string) $request->input('code')) === null) {
            return response()->json(['message' => 'The code is not valid.'], 422);
        }
        $codes = collect(range(1, 8))->map(fn () => Str::upper(Str::random(5).'-'.Str::random(5)))->all();
        $user->forceFill([
            'two_factor_recovery_codes' => encrypt(array_map(fn ($c) => Hash::make($c), $codes)),
            'two_factor_confirmed_at' => now(),
        ])->save();
        $audit->record('auth.two_factor_enabled', $user);

        return response()->json(['enabled' => true, 'recovery_codes' => $codes], 200, ['Cache-Control' => 'no-store']);
    }

    public function disable(Request $request, AuditLogger $audit)
    {
        $user = $request->user();
        if (! Hash::check((string) $request->input('password'), $user->password)) {
            return response()->json(['message' => 'The password is not correct.'], 422);
        }
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
        $audit->record('auth.two_factor_disabled', $user);

        return response()->json(['enabled' => false]);
    }

    /** Second step of the login. Accepts a 6-digit code (no replay of the same time step) or a one-time recovery code. */
    public function challenge(Request $request, AuditLogger $audit)
    {
        $pending = $request->session()->get(self::PENDING);
        if (! $pending || now()->timestamp - $pending['at'] > 300) {
            $request->session()->forget(self::PENDING);

            return response()->json(['message' => 'The login has expired. Sign in again.'], 401);
        }
        $user = User::find($pending['id']);
        if (! $user || ! $user->two_factor_confirmed_at) {
            return response()->json(['message' => 'Sign in again.'], 401);
        }

        $ok = false;
        $code = (string) $request->input('code', '');
        if ($code !== '') {
            $step = Totp::verify(decrypt($user->two_factor_secret), $code);
            $replayKey = "2fa:last-step:{$user->id}";
            if ($step !== null && $step > (int) Cache::get($replayKey, 0)) {
                Cache::put($replayKey, $step, 120);
                $ok = true;
            }
        } elseif (($recovery = strtoupper(trim((string) $request->input('recovery_code', '')))) !== '') {
            $hashes = decrypt($user->two_factor_recovery_codes) ?: [];
            foreach ($hashes as $i => $hash) {
                if (Hash::check($recovery, $hash)) {
                    unset($hashes[$i]);
                    $user->forceFill(['two_factor_recovery_codes' => encrypt(array_values($hashes))])->save();
                    $audit->record('auth.two_factor_recovery_code_used', $user, ['remaining' => count($hashes)]);
                    $ok = true;
                    break;
                }
            }
        }

        if (! $ok) {
            $audit->record('auth.two_factor_failed', $user);

            return response()->json(['message' => 'The code is not valid.'], 401);
        }

        $request->session()->forget(self::PENDING);
        Auth::login($user, (bool) ($pending['remember'] ?? true));
        $request->session()->forget('reseller_id');
        $request->session()->regenerate();
        $audit->record('auth.login', $user, ['two_factor' => true]);

        return response()->json(['authenticated' => true, 'user' => ['name' => $user->name, 'email' => $user->email, 'role' => 'Master access']]);
    }
}
