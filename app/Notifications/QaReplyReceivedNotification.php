<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\QaReply;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class QaReplyReceivedNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly QaReply $reply) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->reply->loadMissing(['user', 'thread']);
        $responderName = $this->reply->user->name;
        $threadTitle = $this->reply->thread->title;
        $url = route('qa-board.show', $this->reply->qa_thread_id);

        return (new MailMessage)
            ->subject('【Certify LMS】質問スレッドに新しい回答が投稿されました')
            ->greeting("{$notifiable->name} さん")
            ->line("あなたの質問「{$threadTitle}」に{$responderName}さんから回答が投稿されました。")
            ->action('質問スレッドを確認する', $url)
            ->salutation('Certify LMS 運営チーム');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $this->reply->loadMissing(['user', 'thread']);
        $responderName = $this->reply->user->name;
        $threadTitle = $this->reply->thread->title;

        return [
            'notification_type' => 'qa_reply_received',
            'title' => "質問「{$threadTitle}」に回答が届きました",
            'message' => "{$responderName}さん: ".mb_strimwidth($this->reply->body, 0, 80, '…'),
            'url' => route('qa-board.show', $this->reply->qa_thread_id, false),
        ];
    }
}
