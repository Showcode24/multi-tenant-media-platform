<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Reseller extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['password'];

    protected $appends = ['userCount', 'createdAt'];

    public function subscribers()
    {
        return $this->hasMany(Subscriber::class);
    }

    public function getUserCountAttribute()
    {
        if (array_key_exists('userCount', $this->attributes)) {
            return (int) $this->attributes['userCount'];
        }

        return (int) $this->subscribers()->count();
    }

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
}
