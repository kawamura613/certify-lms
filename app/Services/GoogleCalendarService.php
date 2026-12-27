<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GoogleCredential;
use App\Models\Meeting;
use App\Models\User;
use Carbon\Carbon;
use Google\Client as GoogleClient;
use Google\Service\Calendar as GoogleCalendar;
use Google\Service\Calendar\Event as GoogleCalendarEvent;
use Google\Service\Calendar\FreeBusyRequest;
use Google\Service\Calendar\FreeBusyRequestItem;
use Illuminate\Support\Facades\Log;
use Throwable;

class GoogleCalendarService
{
    public function isConfigured(): bool
    {
        return ! empty(config('services.google.client_id'))
            && ! empty(config('services.google.client_secret'));
    }

    public function createAuthUrl(string $state): string
    {
        $client = $this->makeClient();
        $client->setState($state);

        return $client->createAuthUrl();
    }

    /**
     * @return array{access_token: string, refresh_token: ?string, expires_in?: int}
     */
    public function exchangeCode(string $code): array
    {
        $client = $this->makeClient();
        $token = $client->fetchAccessTokenWithAuthCode($code);

        if (isset($token['error'])) {
            throw new \RuntimeException('Google OAuth token exchange failed: '.($token['error_description'] ?? $token['error']));
        }

        return $token;
    }

    /**
     * 連携済コーチについて、指定日の Google カレンダー上で予定が入っている 60 分スロット開始時刻('H:i')配列を返す。
     * 未連携・設定未入力・API 障害時は空配列へフォールバックする。
     *
     * @return array<int, string>
     */
    public function busySlotKeysForDate(User $coach, Carbon $date): array
    {
        $credential = $coach->googleCredential;
        if ($credential === null || ! $this->isConfigured()) {
            return [];
        }

        try {
            $calendar = $this->makeCalendarForCredential($credential);
            $dayStart = $date->copy()->startOfDay();
            $dayEnd = $date->copy()->endOfDay();

            $item = new FreeBusyRequestItem;
            $item->setId($credential->calendar_id);

            $request = new FreeBusyRequest;
            $request->setTimeMin($dayStart->toRfc3339String());
            $request->setTimeMax($dayEnd->toRfc3339String());
            $request->setItems([$item]);

            $response = $calendar->freebusy->query($request);
            $calendars = $response->getCalendars();
            $busyPeriods = isset($calendars[$credential->calendar_id])
                ? $calendars[$credential->calendar_id]->getBusy()
                : [];

            $busyKeys = [];
            foreach ($busyPeriods as $period) {
                $busyStart = Carbon::parse($period->getStart());
                $busyEnd = Carbon::parse($period->getEnd());

                for ($hour = 0; $hour < 24; $hour++) {
                    $slotStart = $dayStart->copy()->setTime($hour, 0);
                    $slotEnd = $slotStart->copy()->addHour();
                    if ($busyStart < $slotEnd && $busyEnd > $slotStart) {
                        $busyKeys[] = $slotStart->format('H:i');
                    }
                }
            }

            return array_values(array_unique($busyKeys));
        } catch (Throwable $e) {
            Log::warning('Google Calendar freebusy query failed; falling back to empty busy slots.', [
                'coach_id' => $coach->id,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * 連携済コーチの Google カレンダーに面談予定を登録し、作成されたイベント ID を返す。
     * 未連携・設定未入力・API 障害時は null へフォールバックする。
     */
    public function createMeetingEvent(Meeting $meeting): ?string
    {
        $meeting->loadMissing(['coach.googleCredential', 'student', 'enrollment.certification']);
        $credential = $meeting->coach?->googleCredential;

        if ($credential === null || ! $this->isConfigured()) {
            return null;
        }

        try {
            $calendar = $this->makeCalendarForCredential($credential);
            $certName = $meeting->enrollment?->certification?->name ?? '資格学習';
            $studentName = $meeting->student?->name ?? '受講生';

            $descriptionLines = array_filter([
                "資格: {$certName}",
                "受講生: {$studentName}",
                $meeting->topic ? "相談内容: {$meeting->topic}" : null,
                $meeting->meeting_url_snapshot ? "面談URL: {$meeting->meeting_url_snapshot}" : null,
            ]);

            $event = new GoogleCalendarEvent([
                'summary' => "【Certify LMS】1on1 面談（{$studentName}）",
                'location' => $meeting->meeting_url_snapshot ?? '',
                'description' => implode("\n", $descriptionLines),
                'start' => [
                    'dateTime' => $meeting->scheduled_at->toRfc3339String(),
                ],
                'end' => [
                    'dateTime' => $meeting->scheduled_at->copy()->addHour()->toRfc3339String(),
                ],
            ]);

            $created = $calendar->events->insert($credential->calendar_id, $event);

            return $created->getId();
        } catch (Throwable $e) {
            Log::warning('Google Calendar event creation failed; continuing without calendar event.', [
                'meeting_id' => $meeting->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * 連携済コーチの Google カレンダーから面談予定を削除する。
     * 未連携・イベント ID 未保持・API 障害時は例外を握りつぶす。
     */
    public function deleteMeetingEvent(Meeting $meeting): void
    {
        if (empty($meeting->google_calendar_event_id) || ! $this->isConfigured()) {
            return;
        }

        $meeting->loadMissing('coach.googleCredential');
        $credential = $meeting->coach?->googleCredential;

        if ($credential === null) {
            return;
        }

        try {
            $calendar = $this->makeCalendarForCredential($credential);
            $calendar->events->delete($credential->calendar_id, $meeting->google_calendar_event_id);
        } catch (Throwable $e) {
            Log::warning('Google Calendar event deletion failed; continuing cancellation.', [
                'meeting_id' => $meeting->id,
                'event_id' => $meeting->google_calendar_event_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function makeClient(): GoogleClient
    {
        $client = new GoogleClient;
        $client->setClientId((string) config('services.google.client_id'));
        $client->setClientSecret((string) config('services.google.client_secret'));
        $client->setRedirectUri((string) config('services.google.redirect_uri'));
        $client->setAccessType('offline');
        $client->setPrompt('consent');
        $client->setScopes([GoogleCalendar::CALENDAR]);

        return $client;
    }

    private function makeCalendarForCredential(GoogleCredential $credential): GoogleCalendar
    {
        $client = $this->makeClient();
        $client->setAccessToken([
            'access_token' => $credential->access_token,
            'refresh_token' => $credential->refresh_token,
        ]);

        if ($credential->isExpired() && ! empty($credential->refresh_token)) {
            $newToken = $client->fetchAccessTokenWithRefreshToken($credential->refresh_token);
            if (! isset($newToken['error']) && isset($newToken['access_token'])) {

                $credential->update([
                    'access_token' => $newToken['access_token'],
                    'expires_at' => isset($newToken['expires_in'])
                    ? now()->addSeconds((int) $newToken['expires_in'])
                    : $credential->expires_at,
                ]);
            }
        }

        return new GoogleCalendar($client);
    }
}
