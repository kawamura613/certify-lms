<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\MeetingStatus;
use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\Notifications\MeetingReminderNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SendMeetingRemindersCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_eve_window_sends_reminders_once_for_tomorrows_reserved_meetings(): void
    {
        Notification::fake();

        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($cert)->create();

        // 対象：翌日の予約済み面談
        $tomorrowMeeting = Meeting::factory()->create([
            'enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'coach_id' => $coach->id,
            'scheduled_at' => now()->addDay()->setTime(14, 0),
            'status' => MeetingStatus::Reserved,
        ]);

        // 対象外：翌日のキャンセル済み面談
        Meeting::factory()->create([
            'enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'coach_id' => $coach->id,
            'scheduled_at' => now()->addDay()->setTime(16, 0),
            'status' => MeetingStatus::Canceled,
        ]);

        // 対象外：明後日の予約済み面談
        Meeting::factory()->create([
            'enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'coach_id' => $coach->id,
            'scheduled_at' => now()->addDays(2)->setTime(14, 0),
            'status' => MeetingStatus::Reserved,
        ]);

        // 1回目の実行：受講生とコーチの双方に 1 通ずつ送信される
        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'eve'])
            ->assertSuccessful();

        Notification::assertSentToTimes($student, MeetingReminderNotification::class, 1);
        Notification::assertSentToTimes($coach, MeetingReminderNotification::class, 1);
        $this->assertNotNull($tomorrowMeeting->fresh()->eve_reminder_sent_at);

        // 2回目の再実行：重複配信されない（合計送信回数が 1 回のまま）
        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'eve'])
            ->assertSuccessful();

        Notification::assertSentToTimes($student, MeetingReminderNotification::class, 1);
        Notification::assertSentToTimes($coach, MeetingReminderNotification::class, 1);
    }

    public function test_one_hour_before_window_sends_reminders_and_skips_inactive_users(): void
    {
        Notification::fake();

        $student = User::factory()->student()->inProgress()->create();
        $withdrawnCoach = User::factory()->coach()->create(['status' => UserStatus::Withdrawn]);
        $cert = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($cert)->create();

        // 対象：45分後の予約済み面談
        $soonMeeting = Meeting::factory()->create([
            'enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'coach_id' => $withdrawnCoach->id,
            'scheduled_at' => now()->addMinutes(45),
            'status' => MeetingStatus::Reserved,
        ]);

        // 対象外：3時間後の予約済み面談
        Meeting::factory()->create([
            'enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'coach_id' => $withdrawnCoach->id,
            'scheduled_at' => now()->addHours(3),
            'status' => MeetingStatus::Reserved,
        ]);

        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'one_hour_before'])
            ->assertSuccessful();

        Notification::assertSentToTimes($student, MeetingReminderNotification::class, 1);
        Notification::assertNotSentTo($withdrawnCoach, MeetingReminderNotification::class);
        $this->assertNotNull($soonMeeting->fresh()->one_hour_reminder_sent_at);
    }

    public function test_invalid_window_option_returns_failure(): void
    {
        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'invalid'])
            ->assertFailed();
    }
}
