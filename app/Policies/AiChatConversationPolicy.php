<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\AiChatConversation;
use App\Models\User;

class AiChatConversationPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->isActiveStudent($user);
    }

    public function create(User $user): bool
    {
        return $this->isActiveStudent($user);
    }

    public function view(User $user, AiChatConversation $conversation): bool
    {
        return $this->isActiveStudent($user) && $conversation->user_id === $user->id;
    }

    public function update(User $user, AiChatConversation $conversation): bool
    {
        return $this->isActiveStudent($user) && $conversation->user_id === $user->id;
    }

    public function delete(User $user, AiChatConversation $conversation): bool
    {
        return $this->isActiveStudent($user) && $conversation->user_id === $user->id;
    }

    private function isActiveStudent(User $user): bool
    {
        return $user->role === UserRole::Student && $user->status === UserStatus::InProgress;
    }
}
