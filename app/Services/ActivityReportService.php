<?php

namespace App\Services;

use App\Models\AuditLog;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Filtering and formatting for the admin activity report (Laporan Aktivitas).
 */
class ActivityReportService
{
    public const PERIODS = [
        'today' => 'Hari Ini',
        '7d' => '7 Hari Terakhir',
        '30d' => '30 Hari Terakhir',
        '90d' => '90 Hari Terakhir',
    ];

    public function validateFilters(Request $request): array
    {
        return $request->validate([
            'period' => ['nullable', Rule::in(array_keys(self::PERIODS))],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'role' => ['nullable', Rule::in(array_keys(AuditLog::ROLES))],
            'module' => ['nullable', Rule::in(array_keys(AuditLog::MODULES))],
            'status' => ['nullable', Rule::in(array_keys(AuditLog::STATUSES))],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'event' => ['nullable', 'string', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(['latest', 'oldest'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
    }

    public function query(array $filters): Builder
    {
        [$from, $to] = $this->dateRange($filters);
        $search = trim((string) ($filters['search'] ?? ''));
        $direction = ($filters['sort'] ?? 'latest') === 'oldest' ? 'asc' : 'desc';

        return AuditLog::query()
            ->with(['user:id,name,username,role', 'user.teacher:id,user_id,employee_no', 'user.student:id,user_id,nisn'])
            ->when($from, fn ($q, $v) => $q->where('created_at', '>=', $v))
            ->when($to, fn ($q, $v) => $q->where('created_at', '<=', $v))
            ->when($filters['role'] ?? null, fn ($q, $v) => $q->where('role', $v))
            ->when($filters['module'] ?? null, fn ($q, $v) => $q->where('module', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['user_id'] ?? null, fn ($q, $v) => $q->where('user_id', $v))
            ->when($filters['event'] ?? null, fn ($q, $v) => $q->where('event', $v))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.$search.'%';
                $q->where(function ($q) use ($like) {
                    $q->where('description', 'like', $like)
                        ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)->orWhere('username', 'like', $like));
                });
            })
            ->orderBy('created_at', $direction)
            ->orderBy('id', $direction);
    }

    public function format(AuditLog $log): array
    {
        $user = $log->user;
        $role = $log->role ?? $user?->role;
        [$identityLabel, $identityNumber] = match ($user?->role) {
            'teacher' => ['NIP', $user->teacher?->employee_no],
            'student' => ['NISN', $user->student?->nisn],
            'parent' => ['NISN Anak', $user->username],
            null => [null, null],
            default => ['Username', $user->username],
        };

        return [
            'id' => $log->id,
            'created_at' => $log->created_at?->toIso8601String(),
            'event' => $log->event,
            'module' => $log->module,
            'module_label' => AuditLog::MODULES[$log->module] ?? null,
            'status' => $log->status ?? AuditLog::STATUS_SUCCESS,
            'status_label' => AuditLog::STATUSES[$log->status ?? AuditLog::STATUS_SUCCESS],
            'description' => $log->description ?? $log->event,
            'detail' => $this->decodeDetail($log->detail),
            'ip_address' => $log->ip_address,
            'role' => $role,
            'role_label' => AuditLog::ROLES[$role] ?? null,
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'identity_label' => $identityLabel,
                'identity_number' => $identityNumber,
            ] : null,
            'entity_type' => $log->entity_type ? class_basename($log->entity_type) : null,
            'entity_id' => $log->entity_id,
        ];
    }

    public function filterOptions(): array
    {
        $options = fn (array $map) => collect($map)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values();

        return [
            'periods' => $options(self::PERIODS),
            'roles' => $options(AuditLog::ROLES),
            'modules' => $options(AuditLog::MODULES),
            'statuses' => $options(AuditLog::STATUSES),
        ];
    }

    /** @return array{0: ?Carbon, 1: ?Carbon} */
    private function dateRange(array $filters): array
    {
        $from = isset($filters['date_from']) ? Carbon::parse($filters['date_from'])->startOfDay() : null;
        $to = isset($filters['date_to']) ? Carbon::parse($filters['date_to'])->endOfDay() : null;

        if ($from === null && $to === null && isset($filters['period'])) {
            $from = match ($filters['period']) {
                'today' => now()->startOfDay(),
                '7d' => now()->subDays(6)->startOfDay(),
                '30d' => now()->subDays(29)->startOfDay(),
                '90d' => now()->subDays(89)->startOfDay(),
            };
        }

        return [$from, $to];
    }

    private function decodeDetail(?string $detail): mixed
    {
        if ($detail === null) {
            return null;
        }

        $decoded = json_decode($detail, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $detail;
    }
}
