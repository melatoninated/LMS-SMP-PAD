<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\NotificationLog;
use App\Models\UserNotification;
use App\Services\NotificationService;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request, NotificationService $service)
    {
        $filters = $request->validate([
            'unread_only' => ['nullable', 'boolean'],
            'type' => ['nullable', 'string', 'max:60'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();

        $query = UserNotification::query()
            ->where('user_id', $user->id)
            ->when($request->boolean('unread_only'), fn ($q) => $q->where('is_read', false))
            ->when(! empty($filters['type']), fn ($q) => $q->where('type', $filters['type']))
            ->latest('created_at')
            ->latest('id');

        $paginator = $query
            ->paginate($filters['per_page'] ?? 20)
            ->withQueryString()
            ->through(fn (UserNotification $notification) => $service->formatNotification($notification));

        $unreadCount = UserNotification::query()
            ->where('user_id', $user->id)
            ->where('is_read', false)
            ->count();

        return response()->json(array_merge($paginator->toArray(), [
            'unread_count' => $unreadCount,
        ]));
    }

    public function unreadCount(Request $request)
    {
        $unreadCount = UserNotification::query()
            ->where('user_id', $request->user()->id)
            ->where('is_read', false)
            ->count();

        return response()->json([
            'data' => [
                'unread_count' => $unreadCount,
            ],
        ]);
    }

    public function markAsRead(Request $request, UserNotification $notification, NotificationService $service)
    {
        abort_unless($notification->user_id === $request->user()->id, 403, 'Notifikasi tidak ditemukan.');

        if (! $notification->is_read) {
            $notification->update([
                'is_read' => true,
                'read_at' => now(),
            ]);
        }

        return response()->json([
            'data' => $service->formatNotification($notification->fresh()),
            'message' => 'Notifikasi ditandai sudah dibaca.',
        ]);
    }

    public function markAllAsRead(Request $request)
    {
        $updated = UserNotification::query()
            ->where('user_id', $request->user()->id)
            ->where('is_read', false)
            ->update([
                'is_read' => true,
                'read_at' => now(),
            ]);

        return response()->json([
            'data' => [
                'marked_count' => $updated,
                'unread_count' => 0,
            ],
            'message' => 'Semua notifikasi ditandai sudah dibaca.',
        ]);
    }

    public function destroy(Request $request, UserNotification $notification)
    {
        abort_unless($notification->user_id === $request->user()->id, 403, 'Notifikasi tidak ditemukan.');

        $notification->delete();

        return response()->noContent();
    }

    public function logs(Request $request, NotificationService $service)
    {
        $filters = $request->validate([
            'event' => ['nullable', 'string', 'max:60'],
            'status' => ['nullable', 'in:sent,failed,skipped'],
            'channel' => ['nullable', 'string', 'max:30'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $baseQuery = NotificationLog::query()
            ->with(['user:id,name,username,role', 'triggeredBy:id,name,username,role'])
            ->when(! empty($filters['event']), fn ($q) => $q->where('event', $filters['event']))
            ->when(! empty($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(! empty($filters['channel']), fn ($q) => $q->where('channel', $filters['channel']))
            ->when(! empty($filters['user_id']), fn ($q) => $q->where('user_id', $filters['user_id']))
            ->when(! empty($filters['date_from']), fn ($q) => $q->whereDate('created_at', '>=', $filters['date_from']))
            ->when(! empty($filters['date_to']), fn ($q) => $q->whereDate('created_at', '<=', $filters['date_to']))
            ->when(! empty($filters['search']), function ($q) use ($filters) {
                $term = '%'.$filters['search'].'%';
                $q->where(function ($sub) use ($term) {
                    $sub->where('title', 'like', $term)
                        ->orWhere('message', 'like', $term)
                        ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $term)->orWhere('username', 'like', $term));
                });
            });

        $paginator = (clone $baseQuery)
            ->latest('created_at')
            ->latest('id')
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString()
            ->through(fn (NotificationLog $log) => $service->formatLog($log));

        return response()->json($paginator);
    }
}
