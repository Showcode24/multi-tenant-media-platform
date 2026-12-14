<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Legacy informational server record (not used for routing; see ProviderLine). */
class Server extends Model
{
    protected $fillable = ['name', 'host', 'capacity', 'status'];
}
