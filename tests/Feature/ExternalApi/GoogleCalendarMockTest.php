<?php

declare(strict_types=1);

namespace Tests\Feature\ExternalApi;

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
use Google\Client as GoogleClient;
use Google\Service\Calendar as GoogleCalendar;
use Google\Service\Calendar\FreeBusyCalendar;
use Google\Service\Calendar\FreeBusyResponse;
use Google\Service\Calendar\Resource\Freebusy;
use Google\Service\Calendar\TimePeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('external-api')]
class GoogleCalendarMockTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_token_is_automatically_refreshed_and_persisted(): void
    {
        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
            'services.google.redirect_uri' => 'http://localhost/settings/google-calendar/callback',
        ]);

        $coach = User::factory()->coach()->inProgress()->create();
        $credential = GoogleCredential::create([
            'user_id' => $coach->id,
            'calendar_id' => 'primary',
            'access_token' => 'expired-access-token',
            'refresh_token' => 'valid-refresh-token',
            'expires_at' => now()->subMinutes(10),
            'connected_at' => now()->subDay(),
        ]);

        $googleClient = Mockery::mock(GoogleClient::class);
        $googleClient->shouldReceive('setClientId', 'setClientSecret', 'setRedirectUri', 'setAccessType', 'setPrompt', 'setScopes');
        $googleClient->shouldReceive('setAccessToken')->once();
        $googleClient->shouldReceive('fetchAccessTokenWithRefreshToken')
            ->once()
            ->with('valid-refresh-token')
            ->andReturn([
                'access_token' => 'refreshed-access-token',
                'expires_in' => 3600,
            ]);

        $freeBusyCal = new FreeBusyCalendar;
        $period = new TimePeriod;
        $monday = now()->startOfDay()->next(Carbon::MONDAY);
        $period->setStart($monday->copy()->setTime(10, 0)->toRfc3339String());
        $period->setEnd($monday->copy()->setTime(11, 0)->toRfc3339String());
        $freeBusyCal->setBusy([$period]);

        $fbResponse = new FreeBusyResponse;
        $fbResponse->setCalendars(['primary' => $freeBusyCal]);

        $freebusyResource = Mockery::mock(Freebusy::class);
        $freebusyResource->shouldReceive('query')->once()->andReturn($fbResponse);

        $calendarService = new class($googleClient, $freebusyResource) extends GoogleCalendarService
        {
            public function __construct(
                private readonly GoogleClient $mockClient,
                private readonly object $mockFreebusy,
            ) {}

            protected function newGoogleClient(): GoogleClient
            {
                return $this->mockClient;
            }

            protected function newGoogleCalendar(GoogleClient $client): GoogleCalendar
            {
                $cal = Mockery::mock(GoogleCalendar::class);
                $cal->freebusy = $this->mockFreebusy;

                return $cal;
            }
        };

        $busy = $calendarService->busySlotKeysForDate($coach->fresh(), $monday);

        $this->assertSame(['10:00'], $busy);
        $this->assertSame('refreshed-access-token', $credential->fresh()->access_token);
    }

    public function test_api_failures_fallback_gracefully_without_blocking_booking_or_cancellation(): void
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
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '12:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($cert)->learning()->create();
        $monday = now()->startOfDay()->next(Carbon::MONDAY);

        // Google Calendar 側が障害を起こしてもフォールバックで予約・キャンセルが成立する
        $mock = Mockery::mock(GoogleCalendarService::class);
        $mock->shouldReceive('busySlotKeysForDate')->andReturn([]);
        $mock->shouldReceive('createMeetingEvent')->once()->andReturn(null);
        $mock->shouldReceive('deleteMeetingEvent')->once();
        $this->app->instance(GoogleCalendarService::class, $mock);

        $slots = app(MeetingAvailabilityService::class)->slotsForCertification($cert, $monday);
        $this->assertCount(3, $slots);

        $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $monday->copy()->setTime(10, 0)->format('Y-m-d\TH:i:s'),
            'topic' => '障害時フォールバック検証',
        ])->assertRedirect();

        $meeting = Meeting::firstOrFail();
        $this->assertSame(MeetingStatus::Reserved, $meeting->status);
        $this->assertNull($meeting->google_calendar_event_id);

        // すでに Google 側で削除済みのイベントでもキャンセルは正常完了する
        $meeting->update(['google_calendar_event_id' => 'already-deleted-event']);
        $this->actingAs($student)->post(route('meetings.cancel', $meeting))->assertRedirect();
        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
    }
}
