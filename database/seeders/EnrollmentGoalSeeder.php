<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\EnrollmentStatus;
use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\User;
use Illuminate\Database\Seeder;

class EnrollmentGoalSeeder extends Seeder
{
    public function run(): void
    {
        $student = User::query()->where('email', 'student@certify-lms.test')->first();

        if ($student !== null) {
            $studentEnrollment = Enrollment::query()
                ->where('user_id', $student->id)
                ->where('status', EnrollmentStatus::Learning)
                ->first();

            if ($studentEnrollment !== null) {
                $samples = [
                    [
                        'title' => '過去問 5 年分を 2 周解き終える',
                        'target_date' => now()->addWeeks(2)->toDateString(),
                        'description' => '間違えた問題はノートにまとめて弱点ドリルで復習する。',
                        'achieved_at' => null,
                    ],
                    [
                        'title' => '模擬試験で正答率 80% 以上を安定して取る',
                        'target_date' => now()->addMonth()->toDateString(),
                        'description' => '本番と同じ時間配分で 3 回連続 80 点以上を目指す。',
                        'achieved_at' => null,
                    ],
                    [
                        'title' => '基礎タームの全セクションを完了する',
                        'target_date' => now()->subDays(5)->toDateString(),
                        'description' => 'まずは全体像を掴むために全章を一通り読む。',
                        'achieved_at' => now()->subDays(6),
                    ],
                ];

                foreach ($samples as $sample) {
                    EnrollmentGoal::create([
                        'enrollment_id' => $studentEnrollment->id,
                        ...$sample,
                    ]);
                }
            }
        }

        $otherEnrollments = Enrollment::query()
            ->where('status', EnrollmentStatus::Learning)
            ->when($student !== null, fn ($q) => $q->where('user_id', '!=', $student->id))
            ->limit(3)
            ->get();

        foreach ($otherEnrollments as $idx => $enrollment) {
            EnrollmentGoal::create([
                'enrollment_id' => $enrollment->id,
                'title' => '第 '.($idx + 1).' 章の確認テストを満点にする',
                'target_date' => now()->addDays(7 * ($idx + 1))->toDateString(),
                'description' => '毎晩 30 分ずつ演習時間を確保する。',
                'achieved_at' => $idx === 0 ? now()->subDay() : null,
            ]);
        }
    }
}
