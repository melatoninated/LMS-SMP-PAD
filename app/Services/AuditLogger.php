<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;

/**
 * Single entry point for writing activity logs.
 *
 * Logging never breaks the action being logged: any failure (for example a
 * database that has not been migrated yet) is reported and swallowed.
 */
class AuditLogger
{
    /** Request attribute set once an explicit log was written, so the middleware does not log twice. */
    public const REQUEST_FLAG = 'audit_logged';

    /**
     * @param  array{user?: ?User, role?: ?string, module?: ?string, status?: string, description?: ?string,
     *               entity?: ?Model, entity_type?: ?string, entity_id?: ?int, detail?: mixed}  $attributes
     */
    public function log(string $event, array $attributes = []): ?AuditLog
    {
        try {
            $user = array_key_exists('user', $attributes) ? $attributes['user'] : Auth::user();
            $entity = $attributes['entity'] ?? null;
            $detail = $attributes['detail'] ?? null;

            $log = AuditLog::create([
                'user_id' => $user?->id,
                'role' => $attributes['role'] ?? $user?->role,
                'event' => $event,
                'module' => $attributes['module'] ?? null,
                'status' => $attributes['status'] ?? AuditLog::STATUS_SUCCESS,
                'description' => isset($attributes['description']) ? Str::limit($attributes['description'], 495) : null,
                'entity_type' => $entity ? $entity::class : ($attributes['entity_type'] ?? null),
                'entity_id' => $entity?->getKey() ?? ($attributes['entity_id'] ?? null),
                'detail' => is_array($detail) ? json_encode($detail, JSON_UNESCAPED_UNICODE) : $detail,
                'ip_address' => app()->runningInConsole() ? null : request()->ip(),
                'created_at' => now(),
            ]);

            request()->attributes->set(self::REQUEST_FLAG, true);

            return $log;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
