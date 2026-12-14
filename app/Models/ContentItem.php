<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContentItem extends Model
{
    protected $guarded = [];

    protected $appends = ['contentType', 'streamUrl', 'logoUrl'];

    public function getContentTypeAttribute(): string
    {
        return $this->attributes['content_type'] ?? 'live_tv';
    }

    public function getStreamUrlAttribute(): ?string
    {
        return $this->attributes['stream_url'] ?? $this->attributes['streamUrl'] ?? null;
    }

    public function getLogoUrlAttribute(): ?string
    {
        return $this->attributes['logo_url'] ?? $this->attributes['logoUrl'] ?? null;
    }
}
