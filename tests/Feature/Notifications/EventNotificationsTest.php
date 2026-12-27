<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\ChatMessageReceivedNotification;
use App\Notifications\MeetingCanceledNotification;
use App\Notifications\MeetingReservedNotification;
use App\Notifications\QaReplyPostedNotification;
use App\UseCases\Chat\StoreMessageAction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class EventNotificationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_chat_message_notifies_active_other_members_and_excludes_admin_and_non_in_progress(): void
    {
        Notification::fake();

        $sender = User::factory()->student()->inProgress()->create();
        $activeCoach = User::factory()->coach()->inProgress()->create();
        $graduatedStudent = User::factory()->student()->graduated()->create();
        $admin = User::factory()->admin()->inProgress()->create();

        $room = ChatRoom::factory()->create();
        foreach ([$sender, $activeCoach, $graduatedStudent, $admin] as $member) {
            ChatMember::create([
                'chat_room_id' => $room->id,
                'user_id' => $member->id,
                'joined_at' => now(),
            ]);
        }

        app(StoreMessageAction::class)($sender, $room, ['body' => '質問があります']);

        Notification::assertSentTo($activeCoach, ChatMessageReceivedNotification::class, function ($notification) use ($room, $activeCoach) {
            $data = $notification->toArray($activeCoach);

            return $data['url'] === route('chat.show', $room);
        });
        Notification::assertNotSentTo($sender, ChatMessageReceivedNotification::class);
        Notification::assertNotSentTo($graduatedStudent, ChatMessageReceivedNotification::class);
        Notification::assertNotSentTo($admin, ChatMessageReceivedNotification::class);
    }

    public function test_qa_reply_notifies_thread_owner_with_thread_url(): void
    {
        Notification::fake();

        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        Enrollment::factory()->learning()->create([
            'user_id' => $student->id,
            'certification_id' => $cert->id,
        ]);
        $cert->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $coach->id,
            'assigned_at' => now(),
        ]);

        $thread = QaThread::factory()->create([
            'user_id' => $student->id,
            'certification_id' => $cert->id,
        ]);

        $this->actingAs($coach)->post(route('qa-board.replies.store', $thread), [
            'body' => 'こちらが回答です。',
        ])->assertRedirect();

        Notification::assertSentTo($student, QaReplyPostedNotification::class, function ($notification) use ($thread, $student) {
            $data = $notification->toArray($student);

            return $data['url'] === route('qa-board.show', $thread);
        });
        Notification::assertNotSentTo($coach, QaReplyPostedNotification::class);
    }

    public function test_meeting_reserved_notifies_coach_with_coach_meetings_url(): void
    {
        Notification::fake();

        $admin = User::factory()->admin()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $cert->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);

        $scheduledAt = Carbon::now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();

        $enrollment = Enrollment::factory()->for($student, 'user')->for($cert)->learning()->create();

        $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
            'topic' => '面談相談',
        ])->assertRedirect();

        Notification::assertSentTo($coach, MeetingReservedNotification::class, function ($notification) use ($coach) {
            $data = $notification->toArray($coach);

            return $data['url'] === route('coach.meetings.index');
        });
    }

    public function test_meeting_canceled_notifies_counterpart_with_role_specific_meetings_url(): void
    {
        Notification::fake();

        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 5]);
        $coach = User::factory()->coach()->inProgress()->create();

        // 1) 受講生によるキャンセル → コーチに通知、URL は /coach/meetings
        $meeting1 = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(3)->startOfHour(),
        ]);
        $this->actingAs($student)->post(route('meetings.cancel', $meeting1))->assertRedirect();

        Notification::assertSentTo($coach, MeetingCanceledNotification::class, function ($notification) use ($coach) {
            $data = $notification->toArray($coach);

            return $data['url'] === route('coach.meetings.index');
        });

        // 2) コーチによるキャンセル → 受講生に通知、URL は /meetings
        $meeting2 = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(4)->startOfHour(),
        ]);
        $this->actingAs($coach)->post(route('meetings.cancel', $meeting2))->assertRedirect();

        Notification::assertSentTo($student, MeetingCanceledNotification::class, function ($notification) use ($student) {
            $data = $notification->toArray($student);

            return $data['url'] === route('meetings.index');
        });
    }
}
