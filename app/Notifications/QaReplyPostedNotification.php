<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\QaReply;
use App\Models\QaThread;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class QaReplyPostedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [10, 30, 60];

    public function __construct(
        public readonly QaThread $thread,
        public readonly QaReply $reply,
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
        $replierName = $this->reply->user?->name ?? '回答者';
        $url = route('qa-board.show', $this->thread);

        return (new MailMessage)
            ->subject("【Certify LMS】質問「{$this->thread->title}」に回答が投稿されました")
            ->greeting("{$notifiable->name} さん")
            ->line("{$replierName} さんから質問への回答が投稿されました。")
            ->line(mb_strimwidth(preg_replace('/\s+/', ' ', $this->reply->body), 0, 120, '…'))
            ->action('質問スレッドを確認する', $url)
            ->salutation('Certify LMS 運営チーム');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $replierName = $this->reply->user?->name ?? '回答者';

        return [
            'notification_type' => 'qa_reply',
            'qa_thread_id' => $this->thread->id,
            'qa_reply_id' => $this->reply->id,
            'title' => "質問「{$this->thread->title}」に新しい回答があります",
            'message' => "{$replierName}: ".mb_strimwidth(preg_replace('/\s+/', ' ', $this->reply->body), 0, 90, '…'),
            'url' => route('qa-board.show', $this->thread),
        ];
    }
}
