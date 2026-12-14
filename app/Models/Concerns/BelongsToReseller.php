<?php

namespace App\Models\Concerns;

use App\Support\ConsoleActor;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reseller isolation as a query scope: Model::visibleTo($actor) returns everything for the master, only the
 * reseller's own rows for a reseller, and nothing for an anonymous caller.
 */
trait BelongsToReseller
{
    public function scopeVisibleTo(Builder $query, ConsoleActor $actor): Builder
    {
        if ($actor->isMaster()) {
            return $query;
        }
        if ($actor->isReseller()) {
            return $query->where($this->qualifyColumn('reseller_id'), $actor->resellerScope());
        }

        return $query->whereRaw('1 = 0');
    }
}
