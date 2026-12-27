<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Meeting;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MeetingCanceledNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly Meeting $meeting,
        public readonly User $canceledBy,
    ) {}
use App\Enums\UserRole;
use App\Models\Meeting;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MeetingCanceledNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [10, 30, 60];

    public function __construct(
        public readonly Meeting $meeting,
        public readonly User $canceledBy,
    ) {
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->meeting->loadMissing(['enrollment.certification']);
        $certName = $this->meeting->enrollment->certification->name;
        $scheduled = $this->meeting->scheduled_at->format('Y/m/d H:i');
        $url = route('meetings.show', $this->meeting);

        return (new MailMessage)
            ->subject("【Certify LMS】面談予約がキャンセルされました（{$scheduled}〜）")
            ->greeting("{$notifiable->name} さん")
            ->line("{$this->canceledBy->name}さんにより「{$certName}」（{$scheduled}〜）の面談予約がキャンセルされました。")
            ->action('面談詳細を確認する', $url)
        $scheduled = $this->meeting->scheduled_at->format('Y年n月j日 H:i');
        $url = $this->resolveDestinationUrl($notifiable);

        return (new MailMessage)
            ->subject('【Certify LMS】1on1 面談がキャンセルされました')
            ->greeting("{$notifiable->name} さん")
            ->line("{$this->canceledBy->name} さんにより、以下の 1on1 面談がキャンセルされました。")
            ->line("日時: {$scheduled}")
            ->action('面談一覧を確認する', $url)
            ->salutation('Certify LMS 運営チーム');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $this->meeting->loadMissing(['enrollment.certification']);
        $certName = $this->meeting->enrollment->certification->name;
        $scheduled = $this->meeting->scheduled_at->format('Y/m/d H:i');

        return [
            'notification_type' => 'meeting_canceled',
            'title' => '面談予約がキャンセルされました',
            'message' => "{$this->canceledBy->name}さんが「{$certName}」（{$scheduled}〜）の面談をキャンセルしました。",
            'url' => route('meetings.show', $this->meeting, false),
        ];
    }
            'meeting_id' => $this->meeting->id,
            'title' => '1on1 面談がキャンセルされました',
            'message' => "{$this->canceledBy->name} さんが {$scheduled} の面談をキャンセルしました。",
            'url' => $this->resolveDestinationUrl($notifiable),
        ];
    }

    private function resolveDestinationUrl(object $notifiable): string
    {
        if ($notifiable instanceof User && $notifiable->role === UserRole::Coach) {
            return route('coach.meetings.index');
        }

        return route('meetings.index');
    }
}
