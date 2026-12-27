<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\ChatMessageReceivedNotification;
use App\Notifications\MeetingCanceledNotification;
use App\Notifications\QaReplyPostedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_view_notifications_and_mark_as_read(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $otherStudent = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->create(['user_id' => $student->id]);

        $student->notify(new QaReplyPostedNotification(
            $thread,
            QaReply::factory()->create(['qa_thread_id' => $thread->id])
        ));

        /** @var DatabaseNotification $notification */
        $notification = $student->notifications()->firstOrFail();
        $this->assertNull($notification->read_at);

        $this->actingAs($student)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee($thread->title);

        $this->actingAs($otherStudent)
            ->post(route('notifications.markAsRead', $notification))
            ->assertForbidden();

        $this->actingAs($student)
            ->post(route('notifications.markAsRead', $notification))
            ->assertRedirect(route('qa-board.show', $thread, false));

        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_user_can_mark_all_notifications_as_read(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->create(['user_id' => $student->id]);

        $student->notify(new QaReplyPostedNotification(
            $thread,
            QaReply::factory()->create(['qa_thread_id' => $thread->id])
        ));
        $student->notify(new QaReplyPostedNotification(
            $thread,
            QaReply::factory()->create(['qa_thread_id' => $thread->id])
        ));

        $this->assertSame(2, $student->unreadNotifications()->count());

        $this->actingAs($student)
            ->post(route('notifications.markAllAsRead'))
            ->assertRedirect(route('notifications.index'));

        $this->assertSame(0, $student->fresh()->unreadNotifications()->count());
    }

    public function test_chat_and_qa_events_dispatch_database_and_mail_notifications(): void
    {
        Notification::fake();

        $admin = User::factory()->admin()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $withdrawnCoach = User::factory()->coach()->create(['status' => UserStatus::Withdrawn]);
        $cert = Certification::factory()->published()->create();
        $cert->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $enrollment = Enrollment::factory()->for($student)->for($cert)->create();

        $room = ChatRoom::create(['enrollment_id' => $enrollment->id]);
        ChatMember::create(['chat_room_id' => $room->id, 'user_id' => $student->id, 'joined_at' => now()]);
        ChatMember::create(['chat_room_id' => $room->id, 'user_id' => $coach->id, 'joined_at' => now()]);
        ChatMember::create(['chat_room_id' => $room->id, 'user_id' => $withdrawnCoach->id, 'joined_at' => now()]);

        $this->actingAs($student)
            ->post(route('chat.storeMessage', $room), ['body' => '質問メッセージ'])
            ->assertRedirect();

        Notification::assertSentTo($coach, ChatMessageReceivedNotification::class);
        Notification::assertNotSentTo($student, ChatMessageReceivedNotification::class);
        Notification::assertNotSentTo($withdrawnCoach, ChatMessageReceivedNotification::class);

        $thread = QaThread::factory()->create([
            'certification_id' => $cert->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student)
            ->post(route('qa-board.replies.store', $thread), ['body' => '自己回答'])
            ->assertRedirect();

        Notification::assertNotSentTo($student, QaReplyPostedNotification::class);

        $this->actingAs($coach)
            ->post(route('qa-board.replies.store', $thread), ['body' => 'コーチ回答'])
            ->assertRedirect();

        Notification::assertSentTo($student, QaReplyPostedNotification::class);
    }

    public function test_meeting_cancel_notifies_counterparty(): void
    {
        Notification::fake();

        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($cert)->create();

        $meeting = Meeting::factory()->create([
            'enrollment_id' => $enrollment->id,
            'student_id' => $student->id,
            'coach_id' => $coach->id,
            'scheduled_at' => now()->addDays(2),
        ]);

        $this->actingAs($student)
            ->post(route('meetings.cancel', $meeting))
            ->assertRedirect();

        Notification::assertSentTo($coach, MeetingCanceledNotification::class);
        Notification::assertNotSentTo($student, MeetingCanceledNotification::class);
    }

    public function test_admin_cannot_access_notifications_page(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();

        $this->actingAs($admin)
            ->get(route('notifications.index'))
            ->assertForbidden();
    }
}
