<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\UserStatus;
use App\Models\User;
use App\UseCases\Plan\GraduateUserAction;
use Illuminate\Console\Command;

/**
 * プラン期間満了による自動卒業 Schedule Command。日次 00:45 起動。
 *
 * - in_progress + plan_expires_at < now() を抽出
 * - 処理中に status を graduated へ更新するため、取りこぼし防止として chunkById(100) で分割処理する
 * - GraduateUserAction で User.status = graduated に遷移 + UserStatusLog / UserPlanLog 記録
 */
class GraduateExpiredUsersCommand extends Command
{
    private const CHUNK_SIZE = 100;

    protected $signature = 'users:graduate-expired';

    protected $description = 'プラン期間満了のユーザーを graduated に自動遷移する。';

    public function handle(GraduateUserAction $action): int
    {
        $count = 0;

        User::query()
            ->with('plan')
            ->where('status', UserStatus::InProgress->value)
            ->whereNotNull('plan_expires_at')
            ->where('plan_expires_at', '<', now())
            ->chunkById(self::CHUNK_SIZE, function ($users) use ($action, &$count): void {
                foreach ($users as $user) {
                    $action($user);
                    $count++;
                }
            });

        $this->info("Graduated {$count} expired users.");

        return self::SUCCESS;
    }
}
