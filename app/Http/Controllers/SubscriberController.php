<?php

namespace App\Http\Controllers;

use App\Mail\SubscriberWelcomeMail;
use App\Models\ActivityLog;
use App\Models\CreditTransaction;
use App\Models\Package;
use App\Models\Reseller;
use App\Models\Subscriber;
use App\Models\UserGroup;
use App\Support\ConsoleActor;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SubscriberController extends Controller
{
    public function index(Request $request)
    {
        $q = $request->q;
        $resellerId = $request->hasSession() ? $request->session()->get('reseller_id') : null;

        $query = Subscriber::leftJoin('packages', 'packages.id', '=', 'subscribers.package_id')
            ->leftJoin('user_groups', 'user_groups.id', '=', 'subscribers.group_id')
            ->leftJoin('resellers', 'resellers.id', '=', 'subscribers.reseller_id')
            ->select(
                'subscribers.*',
                'subscribers.reseller_id as resellerId',
                'subscribers.expires_at as expiresAt',
                'subscribers.package_id as packageId',
                'subscribers.group_id as groupId',
                'packages.name as packageName',
                'user_groups.name as groupName',
                'resellers.name as resellerName'
            );

        if ($resellerId) {
            $query->where('subscribers.reseller_id', $resellerId);
        }

        if ($q) {
            $query->where(fn ($b) => $b->where('subscribers.name', 'like', "%{$q}%")
                ->orWhere('subscribers.username', 'like', "%{$q}%")
                ->orWhere('subscribers.email', 'like', "%{$q}%"));
        }

        $items = $query->orderBy('subscribers.created_at', 'desc')->get()->map(function ($sub) {
            $sub->resellerId = $sub->reseller_id;
            $sub->expiresAt = $sub->expires_at;
            $sub->packageId = $sub->package_id;
            $sub->groupId = $sub->group_id;
            $sub->maxConnections = (int) ($sub->max_connections ?: 1);
            if (empty($sub->resellerName) && ! empty($sub->reseller_id)) {
                $sub->resellerName = Reseller::find($sub->reseller_id)?->name;
            }
            if (empty($sub->raw_password)) {
                $gen = 'Pass#'.rand(1000, 9999);
                Subscriber::where('id', $sub->id)->update([
                    'raw_password' => $gen,
                    'line_password' => Crypt::encryptString($gen),
                    'password' => Hash::make($gen),
                ]);
                $sub->raw_password = $gen;
            }
            $sub->password = $sub->raw_password;

            return $sub;
        });

        return response()->json(['items' => $items]);
    }

    public function store(Request $request)
    {
        $request->validate(['name' => 'required', 'username' => 'required|unique:subscribers,username']);

        $sessionResellerId = $request->hasSession() ? $request->session()->get('reseller_id') : null;
        $resellerId = $sessionResellerId ?: ($request->has('resellerId') ? $request->input('resellerId') : $request->input('reseller_id'));
        $resellerId = ($resellerId !== null && $resellerId !== '' && $resellerId !== '0') ? $resellerId : null;

        $packageId = $request->has('packageId') ? $request->input('packageId') : $request->input('package_id');
        $packageId = ($packageId !== null && $packageId !== '' && $packageId !== '0') ? $packageId : null;

        $groupId = $request->has('groupId') ? $request->input('groupId') : $request->input('group_id');
        $groupId = ($groupId !== null && $groupId !== '' && $groupId !== '0') ? $groupId : null;

        $expiresAtInput = $request->has('expiresAt') ? $request->input('expiresAt') : $request->input('expires_at');

        $maxConnections = (int) ($request->input('maxConnections', $request->input('max_connections', $request->input('devices', 1))));
        $maxConnections = max(1, min(6, $maxConnections));

        $pkg = $packageId ? Package::find($packageId) : null;
        $days = $pkg ? ($pkg->duration_days ?: 30) : 30;
        $months = max(1, (int) round($days / 30));
        $creditsNeeded = $maxConnections * $months;

        if ($sessionResellerId) {
            $reseller = Reseller::findOrFail($sessionResellerId);

            if ($reseller->credits < $creditsNeeded) {
                return response()->json([
                    'message' => "Insufficient credit balance. This package requires {$creditsNeeded} credit(s) ({$days} days, {$maxConnections} device(s)), but your available balance is {$reseller->credits} credit(s).",
                ], 422);
            }
            $reseller->decrement('credits', $creditsNeeded);

            CreditTransaction::create([
                'reseller_id' => $reseller->id,
                'amount' => $creditsNeeded,
                'direction' => 'used',
                'description' => "Created line for @{$request->username} ({$days} days, {$maxConnections} device(s), {$creditsNeeded} credit(s))",
            ]);

            // Reseller expiry is strictly calculated based on package duration
            $expiresAt = now()->addDays($days);
        } else {
            // Master Admin can override expiration date if provided, or default to package days
            if ($expiresAtInput) {
                $expiresAt = date('Y-m-d H:i:s', strtotime($expiresAtInput));
            } else {
                $expiresAt = now()->addDays($days);
            }
        }

        $rawPassword = $request->password ? trim($request->password) : 'Pass#'.rand(1000, 9999);

        $subscriber = Subscriber::create([
            'name' => trim($request->name),
            'username' => trim($request->username),
            'phone' => $request->phone ? trim($request->phone) : null,
            'email' => $request->email ? trim($request->email) : null,
            'package_id' => $packageId,
            'group_id' => $groupId,
            'reseller_id' => $resellerId,
            'expires_at' => $expiresAt,
            'max_connections' => $maxConnections,
            'status' => $request->input('status', 'active'),
            'password' => Hash::make($rawPassword),
            'raw_password' => $rawPassword,
        ]);

        ActivityLog::create(['event_type' => 'user.created', 'message' => "Subscriber {$subscriber->name} (@{$subscriber->username}) was created.", 'entity_type' => 'user', 'entity_id' => $subscriber->id]);

        if ($subscriber->email) {
            try {
                $packageName = null;
                if ($subscriber->package_id) {
                    $packageName = Package::find($subscriber->package_id)?->name;
                }
                Mail::to($subscriber->email)->send(new SubscriberWelcomeMail($subscriber, $rawPassword, $packageName));
            } catch (\Throwable $e) {
                Log::warning("Subscriber welcome email failed for {$subscriber->email}: ".$e->getMessage());
            }
        }

        $subscriber->password = $rawPassword;
        $subscriber->resellerId = $subscriber->reseller_id;
        $subscriber->expiresAt = $subscriber->expires_at ? (is_string($subscriber->expires_at) ? $subscriber->expires_at : $subscriber->expires_at->toIso8601String()) : null;
        $subscriber->packageId = $subscriber->package_id;
        $subscriber->groupId = $subscriber->group_id;
        $subscriber->resellerName = Reseller::find($subscriber->reseller_id)?->name;
        $subscriber->packageName = Package::find($subscriber->package_id)?->name;
        $subscriber->groupName = UserGroup::find($subscriber->group_id)?->name;

        return response()->json(['item' => $subscriber, 'generated_password' => $rawPassword], 201);
    }

    /**
     * The apiResource route GET /api/users/{id} had no method (it answered 500). Added: scoped to the caller
     * (a reseller sees only their own subscribers, otherwise 404) and never returns a stored password.
     */
    public function show(Request $request, $id)
    {
        $subscriber = Subscriber::visibleTo(ConsoleActor::fromRequest($request))->findOrFail($id);
        $subscriber->makeHidden(['password', 'raw_password']);

        return response()->json(['item' => $subscriber]);
    }

    public function renew(Request $request, $id)
    {
        $sessionResellerId = $request->hasSession() ? $request->session()->get('reseller_id') : null;
        $query = Subscriber::query();
        if ($sessionResellerId) {
            $query->where('reseller_id', $sessionResellerId);
        }

        $subscriber = $query->findOrFail($id);
        $days = (int) $request->input('days', 30);
        if ($days <= 0) {
            $days = 30;
        }

        $effectiveResellerId = $sessionResellerId ?: $subscriber->reseller_id;
        $devices = max(1, min(6, (int) ($subscriber->max_connections ?: 1)));
        $months = max(1, (int) round($days / 30));
        $creditsNeeded = $devices * $months;

        if ($effectiveResellerId) {
            $reseller = Reseller::find($effectiveResellerId);
            if ($reseller) {
                if ($sessionResellerId && $reseller->credits < $creditsNeeded) {
                    return response()->json([
                        'message' => "Insufficient credit balance. Renewing this subscriber requires {$creditsNeeded} credit(s) ({$devices} device(s), {$days} days), but your available balance is {$reseller->credits} credit(s).",
                    ], 422);
                }

                $reseller->decrement('credits', $creditsNeeded);

                CreditTransaction::create([
                    'reseller_id' => $reseller->id,
                    'amount' => $creditsNeeded,
                    'direction' => 'used',
                    'description' => "Renewed line for @{$subscriber->username} (+{$days} days, {$devices} device(s), {$creditsNeeded} credit(s))",
                ]);
            }
        }

        $currentExpiry = $subscriber->expires_at ? Carbon::parse($subscriber->expires_at) : null;
        if ($currentExpiry && $currentExpiry->isFuture()) {
            $newExpiresAt = $currentExpiry->copy()->addDays($days);
        } else {
            $newExpiresAt = now()->addDays($days);
        }

        $subscriber->update([
            'expires_at' => $newExpiresAt->format('Y-m-d H:i:s'),
            'status' => 'active',
        ]);

        ActivityLog::create([
            'event_type' => 'user.renewed',
            'message' => "Subscriber {$subscriber->name} renewed for +{$days} days.",
            'entity_type' => 'user',
            'entity_id' => $subscriber->id,
        ]);

        $subscriber->password = $subscriber->raw_password;
        $subscriber->resellerId = $subscriber->reseller_id;
        $subscriber->expiresAt = $subscriber->expires_at ? (is_string($subscriber->expires_at) ? $subscriber->expires_at : $subscriber->expires_at->toIso8601String()) : null;
        $subscriber->packageId = $subscriber->package_id;
        $subscriber->groupId = $subscriber->group_id;
        $subscriber->maxConnections = (int) ($subscriber->max_connections ?: 1);
        $subscriber->resellerName = Reseller::find($subscriber->reseller_id)?->name;
        $subscriber->packageName = Package::find($subscriber->package_id)?->name;
        $subscriber->groupName = UserGroup::find($subscriber->group_id)?->name;

        return response()->json([
            'item' => $subscriber,
            'message' => "Added {$days} days to @{$subscriber->username} (New expiry: {$subscriber->expiresAt})",
        ]);
    }

    public function update(Request $request, $id)
    {
        $sessionResellerId = $request->hasSession() ? $request->session()->get('reseller_id') : null;
        $query = Subscriber::query();
        if ($sessionResellerId) {
            $query->where('reseller_id', $sessionResellerId);
        }

        $subscriber = $query->findOrFail($id);

        $updateData = [];
        if ($request->has('name')) {
            $updateData['name'] = trim($request->name);
        }
        if ($request->has('username')) {
            $updateData['username'] = trim($request->username);
        }
        if ($request->has('phone')) {
            $updateData['phone'] = $request->phone ? trim($request->phone) : null;
        }
        if ($request->has('email')) {
            $updateData['email'] = $request->email ? trim($request->email) : null;
        }

        // Package, Expiry & Credit deduction logic
        if ($request->has('packageId') || $request->has('package_id')) {
            $pkgIdVal = $request->has('packageId') ? $request->input('packageId') : $request->input('package_id');
            $packageId = ($pkgIdVal !== null && $pkgIdVal !== '' && $pkgIdVal !== '0') ? $pkgIdVal : null;
            $pkg = $packageId ? Package::find($packageId) : null;
            $days = $pkg ? ($pkg->duration_days ?: 30) : 30;
            $updateData['package_id'] = $packageId;
        } else {
            $packageId = $subscriber->package_id;
            $pkg = $packageId ? Package::find($packageId) : null;
            $days = $pkg ? ($pkg->duration_days ?: 30) : 30;
        }

        $newResellerId = ! $sessionResellerId && ($request->has('resellerId') || $request->has('reseller_id'))
            ? ($request->has('resellerId') ? ($request->input('resellerId') ?: null) : ($request->input('reseller_id') ?: null))
            : $subscriber->reseller_id;
        $updateData['reseller_id'] = $newResellerId;

        if ($request->has('maxConnections') || $request->has('max_connections') || $request->has('devices')) {
            $devInput = (int) $request->input('maxConnections', $request->input('max_connections', $request->input('devices')));
            $updateData['max_connections'] = max(1, min(6, $devInput));
        }

        $effectiveResellerId = $sessionResellerId ?: $newResellerId;

        $hasExplicitDate = $request->has('expiresAt') || $request->has('expires_at');
        $explicitDate = $request->has('expiresAt') ? $request->input('expiresAt') : ($request->has('expires_at') ? $request->input('expires_at') : null);
        $isRenewRequested = filter_var($request->input('renew30', false), FILTER_VALIDATE_BOOLEAN)
            || filter_var($request->input('renew', false), FILTER_VALIDATE_BOOLEAN)
            || filter_var($request->input('renewPackage', false), FILTER_VALIDATE_BOOLEAN);

        $currentExpiry = $subscriber->expires_at ? Carbon::parse($subscriber->expires_at) : null;
        $targetExpiry = null;

        if ($explicitDate) {
            $targetExpiry = Carbon::parse($explicitDate);
        } elseif ($sessionResellerId || $isRenewRequested) {
            $targetExpiry = ($currentExpiry && $currentExpiry->isFuture()) ? $currentExpiry->copy()->addDays($days) : now()->addDays($days);
        }

        if ($targetExpiry) {
            $updateData['expires_at'] = $targetExpiry->format('Y-m-d H:i:s');
            if ($subscriber->status === 'expired') {
                $updateData['status'] = 'active';
            }

            // Deduct credit from reseller if renewal requested, or if expiry extended into future
            $isDateChanged = $currentExpiry ? ($targetExpiry->format('Y-m-d') !== $currentExpiry->format('Y-m-d')) : true;
            $isExtended = $isRenewRequested || ($isDateChanged && $currentExpiry && $targetExpiry->gt($currentExpiry));
            if ($effectiveResellerId && $isExtended) {
                $reseller = Reseller::find($effectiveResellerId);
                if ($reseller) {
                    $devices = (int) ($updateData['max_connections'] ?? ($subscriber->max_connections ?: 1));
                    $devices = max(1, min(6, $devices));
                    $months = max(1, (int) round($days / 30));
                    $creditsNeeded = $devices * $months;
                    if ($sessionResellerId && $reseller->credits < $creditsNeeded) {
                        return response()->json([
                            'message' => "Insufficient credit balance. Updating/renewing this subscriber requires {$creditsNeeded} credit(s) ({$devices} device(s), {$days} days), but your available balance is {$reseller->credits} credit(s).",
                        ], 422);
                    }

                    $reseller->decrement('credits', $creditsNeeded);

                    CreditTransaction::create([
                        'reseller_id' => $reseller->id,
                        'amount' => $creditsNeeded,
                        'direction' => 'used',
                        'description' => "Renewed line for @{$subscriber->username} (+{$days} days, {$devices} device(s), {$creditsNeeded} credit(s))",
                    ]);
                }
            }
        }

        if ($request->has('groupId') || $request->has('group_id')) {
            $groupIdVal = $request->has('groupId') ? $request->input('groupId') : $request->input('group_id');
            $updateData['group_id'] = ($groupIdVal !== null && $groupIdVal !== '' && $groupIdVal !== '0') ? $groupIdVal : null;
        }
        if ($request->has('status')) {
            $updateData['status'] = $request->status;
        }
        if ($request->filled('password')) {
            $raw = trim($request->password);
            $updateData['password'] = Hash::make($raw);
            $updateData['raw_password'] = $raw;
        }

        $subscriber->update($updateData);
        ActivityLog::create(['event_type' => 'user.updated', 'message' => "Subscriber {$subscriber->name} was updated.", 'entity_type' => 'user', 'entity_id' => $subscriber->id]);

        $subscriber->password = $subscriber->raw_password;
        $subscriber->resellerId = $subscriber->reseller_id;
        $subscriber->expiresAt = $subscriber->expires_at ? (is_string($subscriber->expires_at) ? $subscriber->expires_at : $subscriber->expires_at->toIso8601String()) : null;
        $subscriber->packageId = $subscriber->package_id;
        $subscriber->groupId = $subscriber->group_id;
        $subscriber->maxConnections = (int) ($subscriber->max_connections ?: 1);
        $subscriber->resellerName = Reseller::find($subscriber->reseller_id)?->name;
        $subscriber->packageName = Package::find($subscriber->package_id)?->name;
        $subscriber->groupName = UserGroup::find($subscriber->group_id)?->name;

        return response()->json(['item' => $subscriber]);
    }

    public function destroy(Request $request, $id)
    {
        $resellerId = $request->hasSession() ? $request->session()->get('reseller_id') : null;
        $query = Subscriber::query();
        if ($resellerId) {
            $query->where('reseller_id', $resellerId);
        }

        $subscriber = $query->findOrFail($id);
        $subscriber->delete();
        ActivityLog::create(['event_type' => 'user.deleted', 'message' => "Subscriber {$subscriber->name} was removed.", 'entity_type' => 'user', 'entity_id' => $id]);

        return response()->noContent();
    }
}
