<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A logical title published to apps under public_id; mapped to provider stream IDs per line. */
class CatalogItem extends Model
{
    /** Titles first seen on a non-primary line get public IDs from this range (below 2^31). */
    public const SECONDARY_ID_OFFSET = 1500000000;

    protected $fillable = ['kind', 'public_id', 'name', 'match_key', 'category_id', 'category_line_id', 'container_extension', 'payload', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'public_id' => 'integer', 'category_line_id' => 'integer'];
    }

    public function sources(): HasMany
    {
        return $this->hasMany(CatalogItemSource::class);
    }

    /**
     * Matching key: lower-case name without bracketed tags, punctuation and repeated spaces, plus the
     * release year when one is present. Two lines' entries are the same title only if their keys match.
     */
    public static function matchKey(string $name): string
    {
        $n = mb_strtolower($name);
        $year = null;
        if (preg_match('/(?:^|[\s(\[\-])((?:19|20)\d{2})(?:[\s)\]]|$)/u', $n, $m)) {
            $year = $m[1];
        }
        $n = preg_replace('/\[[^\]]*\]|\{[^}]*\}/u', ' ', $n);           // [MULTI-SUB], {tags}
        $n = preg_replace('/^\s*[a-z]{2,4}\s*[|:\-]\s+/u', ' ', $n);      // "EN | ", "4K - " prefixes
        $n = preg_replace('/\((?:19|20)\d{2}\)|(?:^|\s)-?\s*(?:19|20)\d{2}\s*$/u', ' ', $n);
        $n = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $n);
        $n = trim(preg_replace('/\s+/u', ' ', $n));

        return mb_substr($n.($year ? '|'.$year : ''), 0, 191);
    }
}
