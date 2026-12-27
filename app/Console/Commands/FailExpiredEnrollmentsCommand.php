<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\EnrollmentStatus;
use App\Models\Enrollment;
use App\Services\DefaultEnrollmentService;
use App\Services\EnrollmentStatusChangeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 目標受験日(exam_date) を過ぎても学習中の Enrollment を学習中止(failed) に自動遷移する Schedule Command。
 *
 * 日次 00:00 起動。exam_date IS NULL の Enrollment は対象外(目標受験日未設定は任意のため)。
 * 処理中に status を failed へ更新するため、取りこぼし防止として chunkById(100) で分割処理する。
 */
class FailExpiredEnrollmentsCommand extends Command
{
    private const CHUNK_SIZE = 100;

    protected $signature = 'enrollments:fail-expired';

    protected $description = '目標受験日を超過した learning Enrollment を failed に自動遷移する。';

    public function handle(
        EnrollmentStatusChangeService $statusChanger,
        DefaultEnrollmentService $defaultEnrollmentService,
    ): int {
        $count = 0;

        Enrollment::query()
            ->with('user')
            ->where('status', EnrollmentStatus::Learning->value)
            ->whereNotNull('exam_date')
            ->whereDate('exam_date', '<', now()->toDateString())
            ->chunkById(self::CHUNK_SIZE, function ($enrollments) use ($statusChanger, $defaultEnrollmentService, &$count): void {
                foreach ($enrollments as $enrollment) {
                    DB::transaction(function () use ($enrollment, $statusChanger, $defaultEnrollmentService) {
                        $enrollment->update(['status' => EnrollmentStatus::Failed->value]);

                        $statusChanger->recordStatusChange(
                            $enrollment,
                            fromStatus: EnrollmentStatus::Learning,
                            toStatus: EnrollmentStatus::Failed,
                            changedBy: null,
                            reason: '試験日超過による自動失敗',
                        );

                        $defaultEnrollmentService->resolveAfterStatusChange(
                            $enrollment->user,
                            $enrollment,
                        );
                    });
                    $count++;
                }
            });

        $this->info("Failed {$count} expired enrollments.");

        return self::SUCCESS;
    }
}
