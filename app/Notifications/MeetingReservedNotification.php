<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Meeting;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MeetingReservedNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly Meeting $meeting) {}
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MeetingReservedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [10, 30, 60];

    public function __construct(public readonly Meeting $meeting)
    {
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
        $this->meeting->loadMissing(['student', 'enrollment.certification']);
        $studentName = $this->meeting->student->name;
        $certName = $this->meeting->enrollment->certification->name;
        $scheduled = $this->meeting->scheduled_at->format('Y/m/d H:i');
        $url = route('meetings.show', $this->meeting);

        return (new MailMessage)
            ->subject("【Certify LMS】面談が予約されました（{$scheduled}〜）")
            ->greeting("{$notifiable->name} さん")
            ->line("{$studentName}さんから「{$certName}」の面談予約が入りました。")
            ->line("日時: {$scheduled}〜")
            ->action('面談詳細を確認する', $url)
        $studentName = $this->meeting->student?->name ?? '受講生';
        $scheduled = $this->meeting->scheduled_at->format('Y年n月j日 H:i');
        $url = route('coach.meetings.index');

        return (new MailMessage)
            ->subject("【Certify LMS】{$studentName} さんから 1on1 面談が予約されました")
            ->greeting("{$notifiable->name} さん")
            ->line("{$studentName} さんから新しい 1on1 面談が予約されました。")
            ->line("日時: {$scheduled}")
            ->action('面談一覧を確認する', $url)
            ->salutation('Certify LMS 運営チーム');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $this->meeting->loadMissing(['student', 'enrollment.certification']);
        $studentName = $this->meeting->student->name;
        $certName = $this->meeting->enrollment->certification->name;
        $studentName = $this->meeting->student?->name ?? '受講生';
        $scheduled = $this->meeting->scheduled_at->format('Y/m/d H:i');

        return [
            'notification_type' => 'meeting_reserved',
            'title' => "{$studentName}さんから面談が予約されました",
            'message' => "「{$certName}」 {$scheduled}〜",
            'url' => route('meetings.show', $this->meeting, false),
            'meeting_id' => $this->meeting->id,
            'title' => "{$studentName} さんから面談予約が入りました",
            'message' => "予約日時: {$scheduled}",
            'url' => route('coach.meetings.index'),
        ];
    }
}
