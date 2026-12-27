<?php

declare(strict_types=1);

namespace Tests\Feature\Commands;

use App\Enums\EnrollmentStatus;
use App\Enums\MeetingStatus;
use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * チャンクサイズ(100件)を超える対象レコードが存在しても、
 * status 更新を伴う処理で取りこぼしなく全件処理されることを検証する(T-B-02)。
 */
class ChunkProcessingCommandsTest extends TestCase
{
    use RefreshDatabase;

    public function test_graduate_expired_users_processes_all_records_across_chunks(): void
    {
        $total = 105;
        User::factory()->student()->inProgress()->count($total)->create([
            'plan_expires_at' => now()->subDay(),
        ]);

        $this->artisan('users:graduate-expired')
            ->expectsOutput("Graduated {$total} expired users.")
            ->assertSuccessful();

        $this->assertSame(0, User::query()->where('status', UserStatus::InProgress)->count());
        $this->assertSame($total, User::query()->where('status', UserStatus::Graduated)->count());
    }

    public function test_fail_expired_enrollments_processes_all_records_across_chunks(): void
    {
        $total = 105;
        $cert = Certification::factory()->published()->create();

        Enrollment::factory()->count($total)->create([
            'certification_id' => $cert->id,
            'status' => EnrollmentStatus::Learning,
            'exam_date' => now()->subDay()->toDateString(),
        ]);

        $this->artisan('enrollments:fail-expired')
            ->expectsOutput("Failed {$total} expired enrollments.")
            ->assertSuccessful();

        $this->assertSame(0, Enrollment::query()->where('status', EnrollmentStatus::Learning)->count());
        $this->assertSame($total, Enrollment::query()->where('status', EnrollmentStatus::Failed)->count());
    }

    public function test_auto_complete_meetings_processes_all_records_across_chunks(): void
    {
        $total = 105;
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($cert)->create();

        Meeting::factory()
            ->count($total)
            ->sequence(fn ($seq) => ['scheduled_at' => now()->subHours(2 + $seq->index)])
            ->create([
                'enrollment_id' => $enrollment->id,
                'student_id' => $student->id,
                'coach_id' => $coach->id,
                'status' => MeetingStatus::Reserved,
            ]);

        $this->artisan('meetings:auto-complete')
            ->expectsOutput("自動完了した面談を {$total} 件処理しました。")
            ->assertSuccessful();

        $this->assertSame(0, Meeting::query()->where('status', MeetingStatus::Reserved)->count());
        $this->assertSame($total, Meeting::query()->where('status', MeetingStatus::Completed)->count());
    }
}
