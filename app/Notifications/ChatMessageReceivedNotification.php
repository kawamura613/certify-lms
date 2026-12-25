<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\ChatMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ChatMessageReceivedNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly ChatMessage $message) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->message->loadMissing(['sender', 'chatRoom.enrollment.certification']);
        $senderName = $this->message->sender->name;
        $certName = $this->message->chatRoom->enrollment->certification->name;
        $url = route('chat.show', $this->message->chat_room_id);

        return (new MailMessage)
            ->subject("【Certify LMS】{$senderName}さんから新しいメッセージが届きました")
            ->greeting("{$notifiable->name} さん")
            ->line("「{$certName}」のチャットルームに新しいメッセージが届きました。")
            ->line("送信者: {$senderName}")
            ->action('チャットを確認する', $url)
            ->salutation('Certify LMS 運営チーム');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $this->message->loadMissing(['sender', 'chatRoom.enrollment.certification']);
        $senderName = $this->message->sender->name;
        $certName = $this->message->chatRoom->enrollment->certification->name;

        return [
            'notification_type' => 'chat_message_received',
            'title' => "{$senderName}さんからメッセージが届きました",
            'message' => "「{$certName}」: ".mb_strimwidth($this->message->body, 0, 80, '…'),
            'url' => route('chat.show', $this->message->chat_room_id, false),
        ];
    }
}
