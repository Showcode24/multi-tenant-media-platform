<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ActivityLog extends Model
{
    protected $guarded = [];

    protected $appends = [
        'createdAt',
        'eventType',
        'entityType',
        'entityId',
    ];

    public function getCreatedAtAttribute(): ?string
    {
        $val = $this->attributes['created_at'] ?? null;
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

    public function getEventTypeAttribute(): ?string
    {
        return $this->attributes['event_type'] ?? null;
    }

    public function getEntityTypeAttribute(): ?string
    {
        return $this->attributes['entity_type'] ?? null;
    }

    public function getEntityIdAttribute()
    {
        return $this->attributes['entity_id'] ?? null;
    }
}
