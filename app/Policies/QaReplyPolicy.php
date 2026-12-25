<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;

class QaReplyPolicy
{
    public function create(User $user, QaThread $thread): bool
    {
        if (! in_array($user->role, [UserRole::Student, UserRole::Coach], true)) {
            return false;
        }

        return $user->can('view', $thread);
    }

    public function update(User $user, QaReply $reply): bool
    {
        return in_array($user->role, [UserRole::Student, UserRole::Coach], true)
            && $reply->user_id === $user->id;
    }

    public function delete(User $user, QaReply $reply): bool
    {
        if ($user->role === UserRole::Admin) {
            return true;
        }

        return in_array($user->role, [UserRole::Student, UserRole::Coach], true)
            && $reply->user_id === $user->id;
    }
}
