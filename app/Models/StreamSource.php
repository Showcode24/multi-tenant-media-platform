<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Legacy upstream source record. Since the multi-provider work it is informational only: provider
 * accounts (with encrypted credentials) live in provider_lines. URLs are never serialised with
 * credentials in them.
 */
class StreamSource extends Model
{
    protected $fillable = ['name', 'url', 'status'];

    public function toArray()
    {
        $data = parent::toArray();
        if (isset($data['url'])) {
            $data['url'] = self::maskUrl((string) $data['url']);
        }

        return $data;
    }

    /** True when the URL carries credentials (user info, username/password query, Xtream /user/pass/ path). */
    public static function urlHasCredentials(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts)) {
            return false;
        }
        if (! empty($parts['user']) || ! empty($parts['pass'])) {
            return true;
        }
        if (! empty($parts['query'])) {
            parse_str($parts['query'], $q);
            if (! empty($q['username']) || ! empty($q['password'])) {
                return true;
            }
        }

        return (bool) preg_match('#/(live|movie|series|timeshift)/[^/]+/[^/]+/#i', (string) ($parts['path'] ?? ''));
    }

    /** The URL with any credentials replaced by "***". */
    public static function maskUrl(string $url): string
    {
        $url = preg_replace('#^([a-z][a-z0-9+.-]*://)[^/@\s]+@#i', '$1***@', $url);
        $url = preg_replace('#([?&](?:username|password)=)[^&\#]*#i', '$1***', $url);

        return preg_replace('#/(live|movie|series|timeshift)/[^/]+/[^/]+/#i', '/$1/***/***/', $url);
    }
}
