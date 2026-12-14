<?php

namespace Tests\Feature;

use App\Http\Controllers\XtreamCodeController;

/**
 * Test seam: records what a route would stream instead of streaming it (proxyStream ends with exit).
 */
/** Records where a playback request would be sent instead of streaming (proxyStream ends the process). */
class CapturingXtreamController extends XtreamCodeController
{
    public static array $captured = [];

    protected function proxyStream($targetUrl, string $defaultContentType = 'video/mp2t', $request = null, ?string $streamId = null, ?string $contextType = null, $subscriber = null, int $attempt = 1, ?string $routeKind = null)
    {
        // 'target': the single URL, or the first candidate's URL; 'candidates': the full candidate list.
        $first = is_array($targetUrl) ? ($targetUrl[0]['url'] ?? null) : $targetUrl;
        self::$captured[] = ['target' => $first, 'candidates' => is_array($targetUrl) ? $targetUrl : null, 'streamId' => $streamId, 'contextType' => $contextType, 'subscriber' => $subscriber, 'routeKind' => $routeKind];

        return response('captured', 200);
    }
}
