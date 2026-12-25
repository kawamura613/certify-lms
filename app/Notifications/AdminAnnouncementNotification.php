<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Announcement;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AdminAnnouncementNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly Announcement $announcement) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = route('notifications.index');

        return (new MailMessage)
            ->subject("【Certify LMS お知らせ】{$this->announcement->title}")
            ->greeting("{$notifiable->name} さん")
            ->line($this->announcement->body)
            ->action('通知一覧を確認する', $url)
            ->salutation('Certify LMS 運営チーム');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'notification_type' => 'admin_announcement',
            'announcement_id' => $this->announcement->id,
            'title' => $this->announcement->title,
            'message' => mb_strimwidth(preg_replace('/\s+/', ' ', $this->announcement->body), 0, 100, '…'),
            'body' => $this->announcement->body,
        ];
    }
}
