<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as NotificationFacade;

/**
 * 業務イベント通知の共通ディスパッチャ。
 *
 * 配信対象ガード:
 * - 管理者(admin)は対象外
 * - ステータスが受講中(in_progress)以外のユーザー(invited / graduated / withdrawn)は対象外
 * - 発火元ユーザー(送信者本人)は対象外
 */
final class NotificationDispatcher
{
    /**
     * @param iterable<User> $recipients
     */
    public function send(iterable $recipients, Notification $notification, ?User $excludeUser = null): void
    {
        $targets = collect($recipients)
            ->filter(fn (?User $user): bool => $user !== null)
            ->unique('id')
            ->filter(function (User $user) use ($excludeUser): bool {
                if ($excludeUser !== null && $user->id === $excludeUser->id) {
                    return false;
                }

                if ($user->role === UserRole::Admin) {
                    return false;
                }

                return $user->status === UserStatus::InProgress;
            })
            ->values();

        if ($targets->isEmpty()) {
            return;
        }

        NotificationFacade::send($targets, $notification);
    }
}
