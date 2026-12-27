<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\View\View;

class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $tab = $request->string('tab', 'all')->toString();

        if (! in_array($tab, ['all', 'unread'], true)) {
            $tab = 'all';
        }

        $query = $user->notifications()->latest();

        if ($tab === 'unread') {
            $query->whereNull('read_at');
        }

        $notifications = $query->paginate(20)->withQueryString();
        $unreadCount = $user->unreadNotifications()->count();

        return view('notifications.index', [
            'notifications' => $notifications,
            'unreadCount' => $unreadCount,
            'tab' => $tab,
        ]);
    }

<<<<<<< HEAD
    public function markAsRead(Request $request, DatabaseNotification $notification): RedirectResponse
    {
        abort_unless(
            $notification->notifiable_type === $request->user()->getMorphClass()
                && $notification->notifiable_id === $request->user()->getKey(),
            403
        );

        $notification->markAsRead();

        $url = is_array($notification->data) ? ($notification->data['url'] ?? null) : null;

=======
    public function show(Request $request, DatabaseNotification $notification): View
    {
        $this->authorizeOwner($request, $notification);

        $notification->markAsRead();

        return view('notifications.show', [
            'notification' => $notification,
        ]);
    }

    public function markAsRead(Request $request, DatabaseNotification $notification): RedirectResponse
    {
        $this->authorizeOwner($request, $notification);

        $notification->markAsRead();

        $data = is_array($notification->data) ? $notification->data : [];
        if (($data['notification_type'] ?? null) === 'admin_announcement') {
            return redirect()->route('notifications.show', $notification);
        }

        $url = $data['url'] ?? null;
>>>>>>> origin/main
        if (is_string($url) && $url !== '') {
            return redirect($url);
        }

        return redirect()->route('notifications.index');
    }

    public function markAllAsRead(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications->markAsRead();

        return redirect()
            ->route('notifications.index')
            ->with('success', 'すべての通知を既読にしました。');
    }
<<<<<<< HEAD
=======

    private function authorizeOwner(Request $request, DatabaseNotification $notification): void
    {
        abort_unless(
            $notification->notifiable_type === $request->user()->getMorphClass()
                && $notification->notifiable_id === $request->user()->getKey(),
            403
        );
    }
>>>>>>> origin/main
}
