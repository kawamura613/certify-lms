<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\UseCases\Meeting\CancelAction;
use App\UseCases\Meeting\FetchAvailabilityAction;
use App\UseCases\Meeting\IndexAction;
use App\UseCases\Meeting\IndexAsCoachAction;
use App\UseCases\Meeting\ShowAction;
use App\UseCases\Meeting\StoreAction;
use App\UseCases\Meeting\UpsertMemoAction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MeetingActionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_action_returns_paginated_meetings_for_student(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->reserved()->forStudent($student)->forCoach($coach)->create([
            'scheduled_at' => now()->addDay(),
        ]);

        $result = app(IndexAction::class)($student, 'upcoming');

        $this->assertTrue($result->contains('id', $meeting->id));
    }

    public function test_index_as_coach_action_returns_paginated_meetings_for_coach(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->create();
        $meeting = Meeting::factory()->reserved()->forStudent($student)->forCoach($coach)->create([
            'scheduled_at' => now()->addDay(),
        ]);

        $result = app(IndexAsCoachAction::class)($coach, ['filter' => 'upcoming']);

        $this->assertTrue($result->contains('id', $meeting->id));
    }

    public function test_show_action_loads_relations(): void
    {
        $meeting = Meeting::factory()->reserved()->create();

        $loaded = app(ShowAction::class)($meeting);

        $this->assertTrue($loaded->relationLoaded('coach'));
        $this->assertTrue($loaded->relationLoaded('student'));
    }

    public function test_store_action_creates_meeting_and_consumes_quota(): void
    {
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();

        CertificationCoachAssignment::create([
            'id' => (string) Str::ulid(),
            'certification_id' => $cert->id,
            'user_id' => $coach->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);

        $scheduledAt = Carbon::now()->addDays(2)->setTime(10, 0, 0);
        CoachAvailability::factory()->create([
            'coach_id' => $coach->id,
            'day_of_week' => $scheduledAt->dayOfWeek,
            'start_time' => '09:00:00',
            'end_time' => '18:00:00',
            'is_active' => true,
        ]);

        $enrollment = Enrollment::factory()->learning()->create([
            'user_id' => $student->id,
            'certification_id' => $cert->id,
        ]);

        $meeting = app(StoreAction::class)($enrollment, [
            'scheduled_at' => $scheduledAt->toIso8601String(),
            'topic' => 'Action単体テスト',
        ]);

        $this->assertSame(MeetingStatus::Reserved, $meeting->status);
        $this->assertSame($coach->id, $meeting->coach_id);
        $this->assertNotNull($meeting->meeting_quota_transaction_id);
    }

    public function test_cancel_action_cancels_reserved_meeting(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 5]);
        $meeting = Meeting::factory()->reserved()->forStudent($student)->create([
            'scheduled_at' => now()->addDay(),
        ]);

        $canceled = app(CancelAction::class)($meeting, $student);

        $this->assertSame(MeetingStatus::Canceled, $canceled->status);
        $this->assertSame($student->id, $canceled->canceled_by_user_id);
    }

    public function test_upsert_memo_action_creates_and_updates_memo(): void
    {
        $meeting = Meeting::factory()->reserved()->create();

        $memo = app(UpsertMemoAction::class)($meeting, '面談メモ内容');

        $this->assertSame('面談メモ内容', $memo->body);
        $this->assertDatabaseHas('meeting_memos', [
            'meeting_id' => $meeting->id,
            'body' => '面談メモ内容',
        ]);
    }

    public function test_fetch_availability_action_returns_slots(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->create();
        $cert = Certification::factory()->published()->create();

        CertificationCoachAssignment::create([
            'id' => (string) Str::ulid(),
            'certification_id' => $cert->id,
            'user_id' => $coach->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);

        $date = Carbon::now()->addDays(2)->startOfDay();
        CoachAvailability::factory()->create([
            'coach_id' => $coach->id,
            'day_of_week' => $date->dayOfWeek,
            'start_time' => '10:00:00',
            'end_time' => '12:00:00',
            'is_active' => true,
        ]);

        $enrollment = Enrollment::factory()->learning()->create([
            'certification_id' => $cert->id,
        ]);

        $slots = app(FetchAvailabilityAction::class)($enrollment, $date);

        $this->assertNotEmpty($slots);
    }
}
