<?php

declare(strict_types=1);

namespace App\Console\Commands\Mentoring;

use App\Enums\MeetingStatus;
use App\Models\Meeting;
use App\UseCases\Meeting\AutoCompleteMeetingAction;
use Illuminate\Console\Command;

/**
 * `scheduled_at + 60 分` を過ぎた reserved 面談を completed に一括遷移する Schedule Command。
 *
 * 15 分間隔で起動し、終了時刻超過の予約を即時に履歴側へ送り出す(運用上のリアルタイム性確保)。
 * 処理中に status を completed へ更新するため、取りこぼし防止として chunkById(100) で分割処理する。
 */
class AutoCompleteMeetingsCommand extends Command
{
    private const CHUNK_SIZE = 100;

    protected $signature = 'meetings:auto-complete';

    protected $description = 'scheduled_at + 60 分を過ぎた予約済の面談を完了状態へ自動遷移する';

    public function handle(AutoCompleteMeetingAction $action): int
    {
        $count = 0;

        Meeting::query()
            ->where('status', MeetingStatus::Reserved->value)
            ->where('scheduled_at', '<', now()->subMinutes(60))
            ->chunkById(self::CHUNK_SIZE, function ($meetings) use ($action, &$count): void {
                foreach ($meetings as $meeting) {
                    $action($meeting);
                    $count++;
                }
            });

        $this->info("自動完了した面談を {$count} 件処理しました。");

        return self::SUCCESS;
    }
}
