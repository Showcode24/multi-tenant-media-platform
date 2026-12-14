<?php

namespace App\Models;

use App\Models\Concerns\BelongsToReseller;
use Illuminate\Database\Eloquent\Model;

class CreditTransaction extends Model
{
    use BelongsToReseller;

    protected $guarded = [];

    protected $appends = [
        'createdAt',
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
}
