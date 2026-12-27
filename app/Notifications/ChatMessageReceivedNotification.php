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
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ChatMessageReceivedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [10, 30, 60];

    public function __construct(public readonly ChatMessage $message)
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
        $this->message->loadMissing(['sender', 'chatRoom.enrollment.certification']);
        $senderName = $this->message->sender->name;
        $certName = $this->message->chatRoom->enrollment->certification->name;
        $url = route('chat.show', $this->message->chat_room_id);

        return (new MailMessage)
            ->subject("【Certify LMS】{$senderName}さんから新しいメッセージが届きました")
            ->greeting("{$notifiable->name} さん")
            ->line("「{$certName}」のチャットルームに新しいメッセージが届きました。")
            ->line("送信者: {$senderName}")
        $senderName = $this->message->sender?->name ?? 'メンバー';
        $url = route('chat.show', $this->message->chat_room_id);

        return (new MailMessage)
            ->subject("【Certify LMS】{$senderName} さんから新しいチャットメッセージが届きました")
            ->greeting("{$notifiable->name} さん")
            ->line("{$senderName} さんからチャットメッセージが届きました。")
            ->line(mb_strimwidth(preg_replace('/\s+/', ' ', $this->message->body), 0, 120, '…'))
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
        $senderName = $this->message->sender?->name ?? 'メンバー';

        return [
            'notification_type' => 'chat_message',
            'chat_room_id' => $this->message->chat_room_id,
            'chat_message_id' => $this->message->id,
            'title' => "{$senderName} さんからの新着メッセージ",
            'message' => mb_strimwidth(preg_replace('/\s+/', ' ', $this->message->body), 0, 100, '…'),
            'url' => route('chat.show', $this->message->chat_room_id),
        ];
    }
}
