<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Meeting;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MeetingReminderNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly Meeting $meeting,
        public readonly string $window,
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
        $this->meeting->loadMissing(['enrollment.certification', 'coach', 'student']);
        $certName = $this->meeting->enrollment->certification->name;
        $scheduled = $this->meeting->scheduled_at->format('Y/m/d H:i');
        $timingLabel = $this->window === 'eve' ? '明日' : 'まもなく（開始1時間前）';
        $url = route('meetings.show', $this->meeting);

        return (new MailMessage)
            ->subject("【Certify LMS リマインダー】{$timingLabel}の面談予定のお知らせ（{$scheduled}〜）")
            ->greeting("{$notifiable->name} さん")
            ->line("{$timingLabel}予定されている1on1面談のリマインダーです。")
            ->line("資格: {$certName}")
            ->line("開始日時: {$scheduled}〜")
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
        $timingLabel = $this->window === 'eve' ? '明日' : '開始1時間前';

        return [
            'notification_type' => 'meeting_reminder',
            'title' => "【面談リマインダー】{$timingLabel}の面談があります（{$scheduled}〜）",
            'message' => "「{$certName}」の1on1面談が {$scheduled} から予定されています。",
            'url' => route('meetings.show', $this->meeting, false),
        ];
    }
}
