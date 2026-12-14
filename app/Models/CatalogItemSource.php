<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The stream ID a logical title has on one provider line. */
class CatalogItemSource extends Model
{
    protected $fillable = ['catalog_item_id', 'provider_line_id', 'kind', 'provider_stream_id', 'container_extension', 'last_seen_at'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'provider_line_id' => 'integer', 'catalog_item_id' => 'integer'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CatalogItem::class, 'catalog_item_id');
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(ProviderLine::class, 'provider_line_id');
    }
}
