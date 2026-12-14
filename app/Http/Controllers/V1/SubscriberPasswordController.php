<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\Subscriber;
use App\Services\Audit\AuditLogger;
use App\Support\ConsoleActor;

/**
 * Shows a subscriber's line password on explicit request (rebuild design §10): reseller-scoped, read from the
 * encrypted line_password, and every reveal is written to the audit log (without the value).
 */
class SubscriberPasswordController extends Controller
{
    public function reveal(ConsoleActor $actor, AuditLogger $audit, int $id)
    {
        $subscriber = Subscriber::visibleTo($actor)->findOrFail($id);
        $audit->record('subscriber.password_revealed', $subscriber);

        return response()->json(['password' => $subscriber->line_password], 200, ['Cache-Control' => 'no-store']);
    }
}
