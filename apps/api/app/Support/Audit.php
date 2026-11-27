<?php

namespace App\Support;

use App\Models\AuditEvent;

/**
 * Append-only audit trail (specification section 16). Call inside the same DB transaction as the
 * mutation it records. Never pass credentials, raw screenshot bytes, private URLs or HR document
 * contents; before/after payloads are redacted defensively anyway.
 */
final class Audit
{
    private const REDACT = '/(password|secret|token|credential|private_key|privatekey|payment_reference|paymentreference|legal_name|legalname|emergency|note|document|base_rate|baserate|amount|salary|bytes|session_uri|transfer_ref)/i';

    /**
     * @param  array{reason?:?string,result?:string,before?:?array,after?:?array,actorType?:string,actorId?:string,actorLabel?:string}  $opts
     */
    public static function log(string $action, string $targetType, ?string $targetId, array $opts = []): AuditEvent
    {
        $ctx = Ctx::get();
        $actorType = $opts['actorType'] ?? ($ctx->device ? 'DEVICE' : ($ctx->user ? 'USER' : 'SERVICE'));
        $actorId = $opts['actorId'] ?? ($ctx->device?->id ?? $ctx->user?->id ?? 'system');
        $actorLabel = $opts['actorLabel'] ?? ($ctx->device?->hostname ?? $ctx->employee?->display_name ?? $ctx->user?->display_name ?? $ctx->user?->email ?? 'System');

        $change = null;
        if (! empty($opts['before']) || ! empty($opts['after'])) {
            $change = array_filter([
                'before' => isset($opts['before']) ? self::redact($opts['before']) : null,
                'after' => isset($opts['after']) ? self::redact($opts['after']) : null,
            ], static fn ($v) => $v !== null);
        }

        return AuditEvent::query()->create([
            'organization_id' => $opts['organizationId'] ?? Ctx::orgId(),
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'actor_label' => $actorLabel,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => (string) ($targetId ?? ''),
            'occurred_at' => now(),
            'request_id' => $ctx->requestId ?: 'system',
            'reason' => $opts['reason'] ?? null,
            'result' => $opts['result'] ?? 'SUCCESS',
            'change' => $change,
        ]);
    }

    /** Audit a denied attempt (kept even though the request itself fails). */
    public static function denied(string $action, string $targetType, ?string $targetId, ?string $reason = null): AuditEvent
    {
        return self::log($action, $targetType, $targetId, ['result' => 'DENIED', 'reason' => $reason]);
    }

    public static function redact(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::REDACT, $key)) {
                $out[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $out[$key] = self::redact($value);
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
