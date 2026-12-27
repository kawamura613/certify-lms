<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\EnrollmentStatus;
use App\Http\Requests\Meeting\AvailabilityRequest;
use App\Http\Requests\Meeting\IndexAsCoachRequest;
use App\Http\Requests\Meeting\IndexRequest;
use App\Http\Requests\Meeting\StoreRequest;
use App\Http\Requests\Meeting\UpsertMemoRequest;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Notifications\MeetingCanceledNotification;
use App\Notifications\MeetingReservedNotification;
use App\Services\GoogleCalendarService;
use App\Services\MeetingQuotaService;
use App\Services\NotificationDispatcher;
use App\UseCases\Meeting\CancelAction;
use App\UseCases\Meeting\FetchAvailabilityAction;
use App\UseCases\Meeting\IndexAction;
use App\UseCases\Meeting\IndexAsCoachAction;
use App\UseCases\Meeting\ShowAction;
use App\UseCases\Meeting\StoreAction;
use App\UseCases\Meeting\UpsertMemoAction;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * 1on1 面談予約 (Meeting) の HTTP エントリポイント。
 *
 * リクエスト受付 + 認可委譲 + Action 呼び出し + レスポンス整形に責務を限定する。
 */
class MeetingController extends Controller
{
    public function index(IndexRequest $request, IndexAction $action, MeetingQuotaService $meetingQuota): View
    {
        $filter = $request->validated('filter') ?? 'upcoming';
        $meetings = $action($request->user(), $filter);

        return view('meeting.index', [
            'meetings' => $meetings,
            'filter' => $filter,
            'meetingsRemaining' => $meetingQuota->remaining($request->user()),
        ]);
    }

    public function indexAsCoach(IndexAsCoachRequest $request, IndexAsCoachAction $action): View
    {
        $filters = $request->validated();
        $filter = $filters['filter'] ?? 'upcoming';

        return view('meeting.coach.index', [
            'meetings' => $action($request->user(), $filters),
            'filter' => $filter,
            'studentFilter' => $filters['student'] ?? null,
            'enrollmentFilter' => $filters['enrollment'] ?? null,
        ]);
    }

    public function show(Meeting $meeting, ShowAction $action): View
    {
        $this->authorize('view', $meeting);

        return view('meeting.show', [
            'meeting' => $action($meeting),
        ]);
    }

    public function create(Enrollment $enrollment, MeetingQuotaService $meetingQuota): View
    {
        $this->authorize('create', Meeting::class);

        abort_unless($enrollment->user_id === auth()->id(), 403);
        abort_unless($enrollment->status === EnrollmentStatus::Learning, 403);

        $enrollment->loadMissing('certification');

        return view('meeting.create', [
            'enrollment' => $enrollment,
            'meetingsRemaining' => $meetingQuota->remaining(auth()->user()),
        ]);
    }

    public function createFallback(): View
    {
        $user = auth()->user();
        $enrollments = $user
            ?->enrollments()
            ->whereIn('status', [EnrollmentStatus::Learning->value, EnrollmentStatus::Passed->value])
            ->with('certification')
            ->get();

        return view('meeting.empty-state', [
            'enrollments' => $enrollments ?? collect(),
        ]);
    }

    /**
     * 受講生の予約申請。残面談回数を確認し、空き枠から過去実績最少のコーチを自動割当して reserved で確定する。
     * 同時刻 race condition は (coach_id, scheduled_at) UNIQUE 違反として検知し 409 へ変換する。
     */
    public function store(Enrollment $enrollment, StoreRequest $request, StoreAction $action): RedirectResponse
    {
        $meeting = $action($enrollment, $request->validated());

        $meeting->loadMissing(['coach', 'student', 'enrollment.certification']);
        if ($meeting->coach !== null) {
            app(NotificationDispatcher::class)->send([
                $meeting->coach,
            ], new MeetingReservedNotification($meeting), $meeting->student);
        }

        $eventId = app(GoogleCalendarService::class)->createMeetingEvent($meeting);
        if ($eventId !== null) {
            $meeting->update(['google_calendar_event_id' => $eventId]);
        }

        return redirect()
            ->route('meetings.show', $meeting)
            ->with('success', '面談を予約しました。');
    }

    public function cancel(Meeting $meeting, CancelAction $action): RedirectResponse
    {
        $this->authorize('cancel', $meeting);

        $actor = auth()->user();
        $action($meeting, $actor);

        $meeting->refresh()->loadMissing(['coach', 'student', 'enrollment.certification']);
        $recipient = $actor->id === $meeting->student_id ? $meeting->coach : $meeting->student;
        if ($recipient !== null) {
            app(NotificationDispatcher::class)->send([
                $recipient,
            ], new MeetingCanceledNotification($meeting, $actor), $actor);
        }
        app(GoogleCalendarService::class)->deleteMeetingEvent($meeting);

        return redirect()
            ->route('meetings.show', $meeting)
            ->with('success', '面談をキャンセルしました。面談回数を返却しました。');
    }

    public function upsertMemo(Meeting $meeting, UpsertMemoRequest $request, UpsertMemoAction $action): RedirectResponse
    {
        $action($meeting, $request->validated('body'));

        return redirect()
            ->route('meetings.show', $meeting)
            ->with('success', '面談メモを保存しました。');
    }

    public function fetchAvailability(
        Enrollment $enrollment,
        AvailabilityRequest $request,
        FetchAvailabilityAction $action,
    ): JsonResponse {
        $date = Carbon::parse($request->validated('date'));
        $slots = $action($enrollment, $date);

        return response()->json([
            'date' => $date->toDateString(),
            'slots' => $slots->map(fn (array $slot) => [
                'slot_start' => $slot['slot_start']->toIso8601String(),
                'slot_end' => $slot['slot_end']->toIso8601String(),
                'available_coach_count' => $slot['available_coach_count'],
            ])->all(),
        ]);
    }
}
