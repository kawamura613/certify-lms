<?php

declare(strict_types=1);

namespace App\UseCases\Chat;

use App\Events\ChatMessageSent;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\ChatRoom;
use App\Models\User;
use App\Notifications\ChatMessageReceivedNotification;
use Illuminate\Support\Facades\DB;

/**
 * ChatRoom にメッセージを INSERT し、送信者の既読時刻を更新したうえで Broadcast を発火する Action。
 */
final class StoreMessageAction
{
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

            DB::afterCommit(function () use ($message, $room, $sender): void {
                $loadedMessage = $message->load(['sender', 'chatRoom.enrollment.certification']);
                broadcast(new ChatMessageSent($loadedMessage))->toOthers();

                $room->members()
                    ->where('user_id', '!=', $sender->id)
                    ->with('user')
                    ->get()
                    ->each(function (ChatMember $member) use ($loadedMessage): void {
                        if ($member->user?->canReceiveStandardNotification()) {
                            $member->user->notify(new ChatMessageReceivedNotification($loadedMessage));
                        }
                    });
            });

            return $message;
        });
    }
}
