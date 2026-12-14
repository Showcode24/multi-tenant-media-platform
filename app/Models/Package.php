<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Package extends Model
{
    protected $guarded = [];

    protected $appends = ['durationDays'];

    public function getDurationDaysAttribute(): int
    {
        return (int) ($this->attributes['duration_days'] ?? $this->attributes['durationDays'] ?? 30);
    }
}
