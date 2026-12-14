<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One upstream connection attempt (statistics only; no URLs or credentials). */
class StreamSession extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'bytes' => 'integer',
            'first_byte_ms' => 'integer',
            'provider_line_id' => 'integer',
            'attempt' => 'integer',
        ];
    }
}
