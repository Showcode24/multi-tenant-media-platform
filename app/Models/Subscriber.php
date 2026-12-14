<?php

namespace App\Models;

use App\Models\Concerns\BelongsToReseller;
use Illuminate\Database\Eloquent\Model;

class Subscriber extends Model
{
    use BelongsToReseller;

    /** Keeps the encrypted line_password in step with raw_password whenever the latter is written (additive). */
    protected static function booted(): void
    {
        static::saving(function (self $sub) {
            if ($sub->isDirty('raw_password') && ! $sub->isDirty('line_password')) {
                $sub->line_password = ($sub->raw_password ?? '') === '' ? null : $sub->raw_password;
            }
        });
    }

    protected $guarded = [];

    protected $hidden = ['password', 'line_password'];

    protected $casts = [
        'line_password' => 'encrypted',
        'expires_at' => 'datetime',
    ];

    protected $appends = [
        'resellerId',
        'expiresAt',
        'packageId',
        'groupId',
        'resellerName',
        'packageName',
        'groupName',
        'maxConnections',
    ];

    public function getMaxConnectionsAttribute(): int
    {
        return (int) ($this->attributes['max_connections'] ?? $this->attributes['maxConnections'] ?? 1);
    }

    public function getResellerIdAttribute()
    {
        return $this->attributes['resellerId'] ?? $this->attributes['reseller_id'] ?? null;
    }

    public function getExpiresAtAttribute(): ?string
    {
        $val = $this->attributes['expiresAt'] ?? $this->attributes['expires_at'] ?? null;
        if (! $val) {
            return null;
        }

        if (is_string($val)) {
            return $val;
        }

        if ($val instanceof \DateTimeInterface) {
            return $val->format('Y-m-d H:i:s');
        }

        return (string) $val;
    }

    public function getPackageIdAttribute()
    {
        return $this->attributes['packageId'] ?? $this->attributes['package_id'] ?? null;
    }

    public function getGroupIdAttribute()
    {
        return $this->attributes['groupId'] ?? $this->attributes['group_id'] ?? null;
    }

    public function getResellerNameAttribute(): ?string
    {
        if (! empty($this->attributes['resellerName'])) {
            return $this->attributes['resellerName'];
        }
        if (! empty($this->attributes['reseller_id'])) {
            return $this->reseller?->name ?? ('Reseller #'.$this->attributes['reseller_id']);
        }

        return 'Direct';
    }

    public function getPackageNameAttribute(): ?string
    {
        if (! empty($this->attributes['packageName'])) {
            return $this->attributes['packageName'];
        }
        if (! empty($this->attributes['package_id'])) {
            return $this->package?->name;
        }

        return 'Unassigned';
    }

    public function getGroupNameAttribute(): ?string
    {
        if (! empty($this->attributes['groupName'])) {
            return $this->attributes['groupName'];
        }
        if (! empty($this->attributes['group_id'])) {
            return $this->group?->name;
        }

        return 'Standard';
    }

    public function reseller()
    {
        return $this->belongsTo(Reseller::class);
    }

    public function package()
    {
        return $this->belongsTo(Package::class);
    }

    public function group()
    {
        return $this->belongsTo(UserGroup::class, 'group_id');
    }
}
