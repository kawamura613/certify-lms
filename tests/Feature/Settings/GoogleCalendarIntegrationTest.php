<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Enums\MeetingStatus;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\GoogleCredential;
use App\Models\Meeting;
use App\Models\User;
use App\Services\GoogleCalendarService;
use App\Services\MeetingAvailabilityService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class GoogleCalendarIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_coach_can_access_google_calendar_routes(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $admin = User::factory()->admin()->inProgress()->create();

        $this->actingAs($student)->get(route('settings.google-calendar.redirect'))->assertForbidden();
        $this->actingAs($admin)->get(route('settings.google-calendar.redirect'))->assertForbidden();
        $this->actingAs($student)->delete(route('settings.google-calendar.destroy'))->assertForbidden();
    }

    public function test_coach_can_connect_and_disconnect_google_calendar(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();

        $mock = Mockery::mock(GoogleCalendarService::class);
        $mock->shouldReceive('isConfigured')->andReturn(true);
        $mock->shouldReceive('createAuthUrl')
            ->twice()
            ->andReturn('https://google.com');
        $mock->shouldReceive('exchangeCode')
            ->once()
            ->with('valid-auth-code')
            ->andReturn([
                'access_token' => 'test-access-token',
                'refresh_token' => 'test-refresh-token',
                'expires_in' => 3600,
            ]);
        $this->app->instance(GoogleCalendarService::class, $mock);

        // 1. OAuth 開始
        $redirectRes = $this->actingAs($coach)->get(route('settings.google-calendar.redirect'));
        $redirectRes->assertRedirect('https://google.com');
        $state = session('google_calendar_oauth_state');
        $this->assertNotEmpty($state);

        // 2. 不正な state は拒否される
        $this->actingAs($coach)
            ->get(route('settings.google-calendar.callback', ['state' => 'invalid-state', 'code' => 'valid-auth-code']))
            ->assertRedirect('/settings/availability')
            ->assertSessionHas('error');
        $this->assertDatabaseCount('google_credentials', 0);

        // 3. 再度 state を発行して正規コールバック → 連携保存
        $this->actingAs($coach)->get(route('settings.google-calendar.redirect'));
        $validState = session('google_calendar_oauth_state');

        $this->actingAs($coach)
            ->get(route('settings.google-calendar.callback', ['state' => $validState, 'code' => 'valid-auth-code']))
            ->assertRedirect('/settings/availability')
            ->assertSessionHas('success');

        $this->assertDatabaseHas('google_credentials', [
            'user_id' => $coach->id,
            'calendar_id' => 'primary',
            'access_token' => 'test-access-token',
        ]);

        // 4. 連携解除
        $this->actingAs($coach)
            ->delete(route('settings.google-calendar.destroy'))
            ->assertRedirect('/settings/availability')
            ->assertSessionHas('success');

        $this->assertDatabaseCount('google_credentials', 0);
    }

    public function test_google_calendar_busy_slots_are_excluded_from_availability(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $cert->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);

        // 月曜 09:00〜12:00（09:00, 10:00, 11:00 の 3 枠）
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '12:00:00')->create();
        $monday = now()->startOfDay()->next(Carbon::MONDAY);

        // 10:00 が Google カレンダー上で予定あり
        $mock = Mockery::mock(GoogleCalendarService::class);
        $mock->shouldReceive('busySlotKeysForDate')
            ->once()
            ->andReturn(['10:00']);
        $this->app->instance(GoogleCalendarService::class, $mock);

        $slots = app(MeetingAvailabilityService::class)->slotsForCertification($cert, $monday);

        $times = $slots->map(fn (array $s) => $s['slot_start']->format('H:i'))->all();
        $this->assertSame(['09:00', '11:00'], $times);
    }

    public function test_meeting_store_and_cancel_sync_google_calendar_events(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create();
        GoogleCredential::create([
            'user_id' => $coach->id,
            'calendar_id' => 'primary',
            'access_token' => 'token',
            'connected_at' => now(),
        ]);

        $cert = Certification::factory()->published()->create();
        $cert->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($cert)->learning()->create();
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);

        $mock = Mockery::mock(GoogleCalendarService::class);
        $mock->shouldReceive('busySlotKeysForDate')->andReturn([]);
        $mock->shouldReceive('createMeetingEvent')->once()->andReturn('gcal-event-123');
        $mock->shouldReceive('deleteMeetingEvent')->once();
        $this->app->instance(GoogleCalendarService::class, $mock);

        // 予約作成 → google_calendar_event_id が保存される
        $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
            'topic' => 'カレンダー連動テスト',
        ])->assertRedirect();

        $meeting = Meeting::firstOrFail();
        $this->assertSame('gcal-event-123', $meeting->google_calendar_event_id);

        // キャンセル → deleteMeetingEvent が呼ばれキャンセル成立
        $this->actingAs($student)->post(route('meetings.cancel', $meeting))->assertRedirect();
        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
    }
}
