<?php

namespace App\Services\Audit;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Writes the security audit trail. Any key that looks like a credential is stored as "[changed]",
 * at any depth, so a password, token or provider secret never reaches the table.
 */
class AuditLogger
{
    public const REDACTED = '[changed]';

    private const SECRET_KEY = '/pass(word)?|secret|token|api[_-]?key|private[_-]?key|credential|otp|2fa|totp|recovery/i';

    public function __construct(private ?Request $request = null) {}

    public function record(string $action, Model|string|null $entity = null, array $changes = [], ?string $entityId = null): AuditLog
    {
        [$actorType, $actorId] = $this->actor();
        $req = $this->request ?? request();

        return AuditLog::create([
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'action' => $action,
            'entity_type' => $entity instanceof Model ? class_basename($entity) : $entity,
            'entity_id' => $entity instanceof Model ? (string) $entity->getKey() : $entityId,
            'changes' => $changes === [] ? null : self::scrub($changes),
            'ip' => $req?->ip(),
            'user_agent' => $req ? substr((string) $req->userAgent(), 0, 255) : null,
        ]);
    }

    /** Before/after pair of the last save of a model (call it after save()), with credentials scrubbed and unchanged fields left out. */
    public static function diff(Model $model): array
    {
        $out = [];
        foreach ($model->getChanges() as $key => $new) {
            if (in_array($key, ['updated_at', 'created_at'], true)) {
                continue;
            }
            $out[$key] = ['from' => $model->getPrevious()[$key] ?? null, 'to' => $new];
        }

        return self::scrub($out);
    }

    public static function scrub(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_KEY, $key)) {
                $data[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $data[$key] = self::scrub($value);
            }
        }

        return $data;
    }

    /** @return array{0: string, 1: int|null} */
    private function actor(): array
    {
        if (Auth::check()) {
            return ['master', (int) Auth::id()];
        }
        $req = $this->request ?? request();
        if ($req && $req->hasSession() && $req->session()->has('reseller_id')) {
            return ['reseller', (int) $req->session()->get('reseller_id')];
        }

        return [app()->runningInConsole() && ! app()->runningUnitTests() ? 'system' : 'anonymous', null];
    }
}
