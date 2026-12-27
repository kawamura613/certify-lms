<?php

declare(strict_types=1);

namespace App\UseCases\Chat;

use App\Events\ChatMessageSent;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\User;
use App\Notifications\ChatMessageReceivedNotification;
use App\Services\NotificationDispatcher;
use Illuminate\Support\Facades\DB;

/**
 * ChatRoom にメッセージを INSERT し、送信者の既読時刻を更新したうえで Broadcast と通知を発火する Action。
 */
final class StoreMessageAction
{
    public function __construct(
        private readonly NotificationDispatcher $dispatcher,
    ) {}

    /**
     * @param array{body: string} $validated
     */
    public function __invoke(User $sender, ChatRoom $room, array $validated): ChatMessage
    {
        return DB::transaction(function () use ($sender, $room, $validated) {
            $message = ChatMessage::create([
                'chat_room_id' => $room->id,
                'sender_user_id' => $sender->id,
                'body' => $validated['body'],
            ]);

            ChatMember::query()
                ->where('chat_room_id', $room->id)
                ->where('user_id', $sender->id)
                ->update(['last_read_at' => now()]);

            $recipients = $room->members()->with('user')->get()->pluck('user')->filter();
            $this->dispatcher->send(
                $recipients,
                new ChatMessageReceivedNotification($message->loadMissing('sender')),
                $sender,
            );

            DB::afterCommit(function () use ($message): void {
                broadcast(new ChatMessageSent($message->load('sender')))->toOthers();
            });

            return $message;
        });
    }
}
