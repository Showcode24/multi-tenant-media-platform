<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Who is calling the console API: the master operator (a logged-in User) or a reseller (session reseller_id).
 * One place for role decisions (rebuild design §8); controllers and query scopes ask this object.
 */
final class ConsoleActor
{
    public const MASTER = 'master';

    public const RESELLER = 'reseller';

    private function __construct(public readonly ?string $role, public readonly ?int $id) {}

    public static function fromRequest(Request $request): self
    {
        if (Auth::check()) {
            return new self(self::MASTER, (int) Auth::id());
        }
        if ($request->hasSession() && $request->session()->has('reseller_id')) {
            return new self(self::RESELLER, (int) $request->session()->get('reseller_id'));
        }

        return new self(null, null);
    }

    public static function master(int $id): self
    {
        return new self(self::MASTER, $id);
    }

    public static function reseller(int $id): self
    {
        return new self(self::RESELLER, $id);
    }

    public function isAuthenticated(): bool
    {
        return $this->role !== null;
    }

    public function isMaster(): bool
    {
        return $this->role === self::MASTER;
    }

    public function isReseller(): bool
    {
        return $this->role === self::RESELLER;
    }

    /** The reseller every query must be limited to, or null for the master (sees everything). */
    public function resellerScope(): ?int
    {
        return $this->isReseller() ? $this->id : null;
    }
}
