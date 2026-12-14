<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserGroup extends Model
{
    protected $guarded = [];

    protected $casts = [
        'categories' => 'array',
    ];

    public function subscribers()
    {
        return $this->hasMany(Subscriber::class, 'group_id');
    }
}
