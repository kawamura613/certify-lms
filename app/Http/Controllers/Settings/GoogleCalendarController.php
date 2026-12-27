<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\GoogleCredential;
use App\Services\GoogleCalendarService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

class GoogleCalendarController extends Controller
{
    private const SESSION_STATE_KEY = 'google_calendar_oauth_state';

    private const SESSION_REDIRECT_KEY = 'google_calendar_oauth_redirect';

    public function redirect(Request $request, GoogleCalendarService $calendarService): RedirectResponse
    {
        $redirectPath = $request->string('redirect_path', '/settings/availability')->toString();
        if (! str_starts_with($redirectPath, '/')) {
            $redirectPath = '/settings/availability';
        }

        if (! $calendarService->isConfigured()) {
            return redirect($redirectPath)
                ->with('error', 'Google カレンダー連携の環境変数が設定されていません。');
        }

        $state = Str::random(40);
        $request->session()->put(self::SESSION_STATE_KEY, $state);
        $request->session()->put(self::SESSION_REDIRECT_KEY, $redirectPath);

        return redirect()->away($calendarService->createAuthUrl($state));
    }

    public function callback(Request $request, GoogleCalendarService $calendarService): RedirectResponse
    {
        $redirectPath = (string) $request->session()->pull(self::SESSION_REDIRECT_KEY, '/settings/availability');
        $expectedState = (string) $request->session()->pull(self::SESSION_STATE_KEY, '');
        $actualState = $request->string('state')->toString();

        if ($expectedState === '' || ! hash_equals($expectedState, $actualState)) {
            return redirect($redirectPath)
                ->with('error', 'Google カレンダー連携の検証に失敗しました。再度お試しください。');
        }

        $code = $request->string('code')->toString();
        if ($code === '') {
            return redirect($redirectPath)
                ->with('error', 'Google カレンダー連携がキャンセルされました。');
        }

        try {
            $token = $calendarService->exchangeCode($code);

            GoogleCredential::updateOrCreate(
                ['user_id' => $request->user()->id],
                [
                    'calendar_id' => 'primary',
                    'access_token' => $token['access_token'],
                    'refresh_token' => $token['refresh_token'] ?? null,
                    'expires_at' => isset($token['expires_in'])
                        ? now()->addSeconds((int) $token['expires_in'])
                        : null,
                    'connected_at' => now(),
                ],
            );

            return redirect($redirectPath)
                ->with('success', 'Google カレンダーと連携しました。');
        } catch (Throwable) {
            return redirect($redirectPath)
                ->with('error', 'Google カレンダーとの連携に失敗しました。時間をおいて再度お試しください。');
        }
    }

    public function destroy(Request $request): RedirectResponse
    {
        $request->user()->googleCredential()?->delete();

        return redirect('/settings/availability')
            ->with('success', 'Google カレンダーとの連携を解除しました。');
    }
}
