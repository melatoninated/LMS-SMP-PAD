<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Login / activity indicators for admin user directories.
 *
 * is_logged_in      = user has at least one non-expired Sanctum token.
 * last_login_at     = latest successful login audit (fallback: newest token).
 * last_activity_at  = latest token use or audit entry.
 */
class LoginActivityService
{
    /**
     * Sets is_logged_in, last_login_at and last_activity_at on every model
     * (models must expose user_id) and returns the number of logged-in users.
     */
    public function attach(Collection $models): int
    {
        $userIds = $models->pluck('user_id')->filter()->unique()->values();

        $tokenStats = $userIds->isEmpty()
            ? collect()
            : DB::table('personal_access_tokens')
                ->select('tokenable_id')
                ->selectRaw('SUM(CASE WHEN expires_at IS NULL OR expires_at > ? THEN 1 ELSE 0 END) as active_tokens_count', [now()])
                ->selectRaw('MAX(COALESCE(last_used_at, created_at)) as last_token_activity_at')
                ->selectRaw('MAX(created_at) as last_token_created_at')
                ->where('tokenable_type', User::class)
                ->whereIn('tokenable_id', $userIds)
                ->groupBy('tokenable_id')
                ->get()
                ->keyBy('tokenable_id');

        $auditStats = $userIds->isEmpty()
            ? collect()
            : DB::table('audit_logs')
                ->select('user_id')
                ->selectRaw('MAX(created_at) as last_audit_at')
                ->selectRaw("MAX(CASE WHEN event IN ('api_login', 'login') AND status = ? THEN created_at END) as last_login_at", [AuditLog::STATUS_SUCCESS])
                ->whereIn('user_id', $userIds)
                ->groupBy('user_id')
                ->get()
                ->keyBy('user_id');

        $loggedIn = 0;

        $models->each(function (Model $model) use ($tokenStats, $auditStats, &$loggedIn) {
            $token = $tokenStats->get($model->user_id);
            $audit = $auditStats->get($model->user_id);

            $isLoggedIn = $token !== null && (int) $token->active_tokens_count > 0;
            if ($isLoggedIn) {
                $loggedIn++;
            }

            $lastLoginRaw = $audit?->last_login_at ?? $token?->last_token_created_at;
            $activity = array_filter([$token?->last_token_activity_at, $audit?->last_audit_at]);
            $lastActivity = $activity === [] ? null : collect($activity)->map(fn ($ts) => Carbon::parse($ts))->max();

            $model->setAttribute('is_logged_in', $isLoggedIn);
            $model->setAttribute('last_login_at', $lastLoginRaw ? Carbon::parse($lastLoginRaw)->toIso8601String() : null);
            $model->setAttribute('last_activity_at', $lastActivity?->toIso8601String());
        });

        return $loggedIn;
    }
}
