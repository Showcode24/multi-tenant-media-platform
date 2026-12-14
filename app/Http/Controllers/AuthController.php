<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Reseller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function session(Request $request)
    {
        $user = Auth::user();
        if ($user) {
            return response()->json([
                'authenticated' => true,
                'user' => [
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => 'Master access',
                ],
            ]);
        }

        $resellerId = $request->session()->get('reseller_id');
        if ($resellerId) {
            $reseller = Reseller::find($resellerId);
            if ($reseller && $reseller->status === 'active') {
                return response()->json([
                    'authenticated' => true,
                    'user' => [
                        'id' => $reseller->id,
                        'name' => $reseller->name,
                        'email' => $reseller->email,
                        'role' => 'Reseller',
                        'credits' => $reseller->credits,
                        'capacity' => $reseller->capacity,
                    ],
                ]);
            }
        }

        return response()->json(['authenticated' => false, 'user' => null]);
    }

    private function safeCheckPassword($password, $hashedPassword)
    {
        if (empty($hashedPassword)) {
            return false;
        }

        try {
            return Hash::check($password, $hashedPassword);
        } catch (\Exception $e) {
            // If it throws an exception (e.g. "This password does not use the Bcrypt algorithm")
            // Fall back to plain string comparison.
            return $password === $hashedPassword;
        } catch (\Error $e) {
            return $password === $hashedPassword;
        }
    }

    public function login(Request $request)
    {
        try {
            $username = strtolower(trim($request->input('username', '')));
            $password = trim($request->input('password', ''));

            if (empty($username) || empty($password)) {
                return response()->json(['message' => 'Please provide both username and password.'], 422);
            }

            $user = User::where(function ($query) use ($username) {
                $query->whereRaw('LOWER(email) = ?', [$username])
                    ->orWhereRaw('LOWER(email) = ?', [$username.'@xtreamcable.local'])
                    ->orWhereRaw('LOWER(name) = ?', [$username]);
            })->first();

            if ($user && $this->safeCheckPassword($password, $user->password)) {
                // Opt-in two-factor login (Phase 1): password accepted, the code is checked at /api/v1/two-factor/challenge.
                if ($user->two_factor_confirmed_at) {
                    $request->session()->put(\App\Http\Controllers\V1\TwoFactorController::PENDING, ['id' => $user->id, 'at' => now()->timestamp, 'remember' => true]);

                    return response()->json(['authenticated' => false, 'two_factor_required' => true]);
                }
                Auth::login($user, true);
                $request->session()->forget('reseller_id');
                $request->session()->regenerate();

                return response()->json([
                    'authenticated' => true,
                    'user' => [
                        'name' => $user->name,
                        'email' => $user->email,
                        'role' => 'Master access',
                    ],
                ]);
            }

            // Check Resellers table
            $reseller = Reseller::where(function ($query) use ($username) {
                $query->whereRaw('LOWER(email) = ?', [$username])
                    ->orWhereRaw('LOWER(name) = ?', [$username]);
            })->first();

            if ($reseller && $this->safeCheckPassword($password, $reseller->password)) {
                if ($reseller->status !== 'active') {
                    return response()->json(['message' => 'Your reseller account is currently suspended.'], 403);
                }

                $request->session()->put('reseller_id', $reseller->id);
                $request->session()->regenerate();

                return response()->json([
                    'authenticated' => true,
                    'user' => [
                        'id' => $reseller->id,
                        'name' => $reseller->name,
                        'email' => $reseller->email,
                        'role' => 'Reseller',
                        'credits' => $reseller->credits,
                        'capacity' => $reseller->capacity,
                    ],
                ]);
            }

            return response()->json(['message' => 'Invalid operator credentials. Please check your username and password.'], 401);
        } catch (\Exception $e) {
            return response()->json(['message' => 'DEBUG ERROR: '.$e->getMessage().' in '.$e->getFile().':'.$e->getLine()], 500);
        } catch (\Error $e) {
            return response()->json(['message' => 'DEBUG FATAL: '.$e->getMessage().' in '.$e->getFile().':'.$e->getLine()], 500);
        }
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->forget('reseller_id');
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['authenticated' => false]);
    }

    public function changePassword(Request $request)
    {
        $currentPassword = $request->input('current_password', $request->input('currentPassword'));
        $newPassword = $request->input('new_password', $request->input('newPassword'));
        $confirmPassword = $request->input('confirm_password', $request->input('confirmPassword'));

        $request->merge([
            'current_password' => $currentPassword,
            'new_password' => $newPassword,
            'confirm_password' => $confirmPassword,
        ]);

        $request->validate([
            'current_password' => 'required|string',
            'new_password' => 'required|string|min:6',
            'confirm_password' => 'required|same:new_password',
        ]);

        $user = Auth::user();
        $resellerId = $request->session()->get('reseller_id');

        if ($user) {
            if (! $this->safeCheckPassword($request->current_password, $user->password)) {
                return response()->json([
                    'message' => 'The current password you provided is incorrect.',
                ], 422);
            }

            $user->password = Hash::make($request->new_password);
            $user->save();

            ActivityLog::create([
                'event_type' => 'security.password_changed',
                'message' => "Master admin {$user->email} updated their login password.",
                'entity_type' => 'user',
                'entity_id' => $user->id,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Master admin password has been changed successfully. Please remember your new password.',
            ]);
        }

        if ($resellerId) {
            $reseller = Reseller::find($resellerId);
            if ($reseller) {
                if (! $this->safeCheckPassword($request->current_password, $reseller->password)) {
                    return response()->json([
                        'message' => 'The current password you provided is incorrect.',
                    ], 422);
                }

                $reseller->password = Hash::make($request->new_password);
                $reseller->raw_password = $request->new_password;
                $reseller->save();

                ActivityLog::create([
                    'event_type' => 'security.password_changed',
                    'message' => "Reseller {$reseller->name} updated their login password.",
                    'entity_type' => 'reseller',
                    'entity_id' => $reseller->id,
                ]);

                return response()->json([
                    'success' => true,
                    'message' => 'Reseller account password has been changed successfully.',
                ]);
            }
        }

        return response()->json(['message' => 'Unauthorized.'], 401);
    }
}
