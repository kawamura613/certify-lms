<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Enrollment;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CompletionApprovedNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly Enrollment $enrollment) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->enrollment->loadMissing('certification');
        $certName = $this->enrollment->certification->name;
        $url = route('enrollments.show', $this->enrollment);

        return (new MailMessage)
            ->subject("【Certify LMS】「{$certName}」の修了証が発行されました")
            ->greeting("{$notifiable->name} さん")
            ->line("おめでとうございます！「{$certName}」の修了証が発行されました。")
            ->action('修了証を確認する', $url)
            ->salutation('Certify LMS 運営チーム');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $this->enrollment->loadMissing('certification');
        $certName = $this->enrollment->certification->name;

        return [
            'notification_type' => 'completion_approved',
            'title' => "「{$certName}」の修了証が発行されました",
            'message' => 'おめでとうございます！受講登録詳細画面から修了証を確認・ダウンロードできます。',
            'url' => route('enrollments.show', $this->enrollment, false),
        ];
    }
}
