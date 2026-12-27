<?php

declare(strict_types=1);

namespace Tests\Feature\Queue;

use App\Enums\AnnouncementTargetType;
use App\Mail\InvitationMail;
use App\Models\Announcement;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\AdminAnnouncementNotification;
use App\Notifications\Auth\ResetPasswordNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class NotificationQueueTest extends TestCase
{
    use RefreshDatabase;

    private function makeAnnouncement(User $admin): Announcement
    {
        return Announcement::create([
            'title' => 'メンテナンスのお知らせ',
            'body' => '明日 2:00〜4:00 にメンテナンスを実施します。',
            'target_type' => AnnouncementTargetType::AllStudents->value,
            'created_by_user_id' => $admin->id,
            'sent_at' => now(),
        ]);
    }

    public function test_jobs_and_failed_jobs_tables_exist(): void
    {
        $this->assertTrue(Schema::hasTable('jobs'));
        $this->assertTrue(Schema::hasTable('failed_jobs'));
    }

    public function test_notifications_and_mailables_implement_should_queue_with_retry_policy(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $announcement = $this->makeAnnouncement($admin);
        $notification = new AdminAnnouncementNotification($announcement);
        $this->assertInstanceOf(ShouldQueue::class, $notification);
        $this->assertSame(3, $notification->tries);
        $this->assertSame([10, 30, 60], $notification->backoff);
        $this->assertTrue($notification->afterCommit);

        $resetNotification = new ResetPasswordNotification('dummy-token');
        $this->assertInstanceOf(ShouldQueue::class, $resetNotification);
        $this->assertSame(3, $resetNotification->tries);
        $this->assertTrue($resetNotification->afterCommit);

        $invitation = Invitation::factory()->create();
        $mail = new InvitationMail($invitation);
        $this->assertInstanceOf(ShouldQueue::class, $mail);
        $this->assertSame(3, $mail->tries);
        $this->assertTrue($mail->afterCommit);
    }

    public function test_announcement_notifications_are_queued_instead_of_sent_synchronously(): void
    {
        Notification::fake();

        $admin = User::factory()->admin()->inProgress()->create();
        $students = User::factory()->student()->inProgress()->count(3)->create();

        $response = $this->actingAs($admin)->post(route('admin.announcements.store'), [
            'title' => 'メンテナンスのお知らせ',
            'body' => '明日 2:00〜4:00 にメンテナンスを実施します。',
            'target_type' => AnnouncementTargetType::AllStudents->value,
        ]);

        $response->assertRedirect();
        Notification::assertSentTo($students, AdminAnnouncementNotification::class);
    }

    public function test_invitation_mail_is_queued(): void
    {
        Mail::fake();

        $invitation = Invitation::factory()->create();
        Mail::to($invitation->email)->send(new InvitationMail($invitation));

        Mail::assertQueued(InvitationMail::class);
    }

    public function test_notification_is_not_dispatched_when_transaction_rolls_back(): void
    {
        config(['queue.default' => 'database']);

        $admin = User::factory()->admin()->inProgress()->create();
        $user = User::factory()->student()->inProgress()->create();
        $announcement = $this->makeAnnouncement($admin);

        try {
            DB::transaction(function () use ($user, $announcement): void {
                $user->notify(new AdminAnnouncementNotification($announcement));
                throw new RuntimeException('Simulated rollback');
            });
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame(0, DB::table('jobs')->count());
    }
}
