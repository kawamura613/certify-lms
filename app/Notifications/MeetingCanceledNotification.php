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
}
