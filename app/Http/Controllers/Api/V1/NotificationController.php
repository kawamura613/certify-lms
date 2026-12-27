<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $tab = $request->string('tab', 'all')->toString();

        $query = $user->notifications()->latest();
        if ($tab === 'unread') {
            $query->whereNull('read_at');
        }

        $items = $query->limit(20)->get()->map(fn (DatabaseNotification $n) => $this->formatNotification($n));
        $unreadCount = $user->unreadNotifications()->count();

        return response()->json([
            'notifications' => $items->values()->all(),
            'unread_count' => $unreadCount,
        ]);
    }

    public function markAsRead(Request $request, DatabaseNotification $notification): JsonResponse
    {
        $this->authorizeOwner($request, $notification);

        $notification->markAsRead();

        $formatted = $this->formatNotification($notification->fresh() ?? $notification);

        return response()->json([
            'notification' => $formatted,
            'unread_count' => $request->user()->unreadNotifications()->count(),
            'redirect_url' => $formatted['url'],
        ]);
    }

    public function markAllAsRead(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications->markAsRead();

        return response()->json([
            'unread_count' => 0,
        ]);
    }

    private function authorizeOwner(Request $request, DatabaseNotification $notification): void
    {
        abort_unless(
            $notification->notifiable_type === $request->user()->getMorphClass()
                && $notification->notifiable_id === $request->user()->getKey(),
            403,
        );
    }

    /**
     * @return array{id: string, title: string, message: string, url: string, is_unread: bool, time: string}
     */
    private function formatNotification(DatabaseNotification $notification): array
    {
        $data = is_array($notification->data) ? $notification->data : [];

        $url = ($data['notification_type'] ?? null) === 'admin_announcement'
            ? route('notifications.show', $notification)
            : (is_string($data['url'] ?? null) && $data['url'] !== '' ? $data['url'] : route('notifications.index'));

        return [
            'id' => $notification->id,
            'title' => (string) ($data['title'] ?? '通知'),
            'message' => (string) ($data['message'] ?? $data['body'] ?? ''),
            'url' => $url,
            'is_unread' => $notification->read_at === null,
            'time' => $notification->created_at?->diffForHumans() ?? '',
        ];
    }
}
