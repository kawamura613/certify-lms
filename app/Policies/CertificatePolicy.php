<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Certificate;
use App\Models\User;

class CertificatePolicy
{
    public function download(User $user, Certificate $certificate): bool
    {
        if ($user->status === UserStatus::Withdrawn || $user->status === UserStatus::Invited) {
            return false;
        }

        return match ($user->role) {
            UserRole::Admin => true,
            UserRole::Coach => in_array($certificate->certification_id, $user->coachingCertificationIds(), true),
            UserRole::Student => $certificate->user_id === $user->id,
            default => false,
        };
    }
}
