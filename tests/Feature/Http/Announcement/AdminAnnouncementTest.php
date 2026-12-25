<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Announcement;

use App\Enums\AnnouncementTargetType;
use App\Enums\EnrollmentStatus;
use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\User;
use App\Notifications\AdminAnnouncementNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AdminAnnouncementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_dispatch_to_all_in_progress_students(): void
    {
        Notification::fake();

        $admin = User::factory()->admin()->inProgress()->create();
        $student1 = User::factory()->student()->inProgress()->create();
        $student2 = User::factory()->student()->inProgress()->create();
        $graduatedStudent = User::factory()->student()->graduated()->create();
        $withdrawnStudent = User::factory()->student()->create(['status' => UserStatus::Withdrawn]);
        $coach = User::factory()->coach()->inProgress()->create();

        $this->actingAs($admin)
            ->post(route('admin.announcements.store'), [
                'title' => '全受講生向けメンテナンス通知',
                'body' => '明日メンテナンスを実施します。',
                'target_type' => AnnouncementTargetType::AllStudents->value,
            ])
            ->assertRedirect();

        $announcement = Announcement::firstOrFail();
        $this->assertSame(2, $announcement->dispatched_count);
        $this->assertNotNull($announcement->dispatched_at);

        Notification::assertSentTo($student1, AdminAnnouncementNotification::class);
        Notification::assertSentTo($student2, AdminAnnouncementNotification::class);
        Notification::assertNotSentTo($graduatedStudent, AdminAnnouncementNotification::class);
        Notification::assertNotSentTo($withdrawnStudent, AdminAnnouncementNotification::class);
        Notification::assertNotSentTo($coach, AdminAnnouncementNotification::class);
    }

    public function test_admin_can_dispatch_to_certification_students_only(): void
    {
        Notification::fake();

        $admin = User::factory()->admin()->inProgress()->create();
        $targetCert = Certification::factory()->published()->create();
        $otherCert = Certification::factory()->published()->create();

        $targetStudent = User::factory()->student()->inProgress()->create();
        $otherStudent = User::factory()->student()->inProgress()->create();

        Enrollment::factory()->for($targetStudent)->for($targetCert)->create(['status' => EnrollmentStatus::Learning]);
        Enrollment::factory()->for($otherStudent)->for($otherCert)->create(['status' => EnrollmentStatus::Learning]);

        $this->actingAs($admin)
            ->post(route('admin.announcements.store'), [
                'title' => '資格限定のお知らせ',
                'body' => '対象資格の試験日程について',
                'target_type' => AnnouncementTargetType::Certification->value,
                'target_certification_id' => $targetCert->id,
            ])
            ->assertRedirect();

        $this->assertSame(1, Announcement::firstOrFail()->dispatched_count);
        Notification::assertSentTo($targetStudent, AdminAnnouncementNotification::class);
        Notification::assertNotSentTo($otherStudent, AdminAnnouncementNotification::class);
    }

    public function test_admin_can_dispatch_to_single_user_and_student_can_view_detail(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $targetStudent = User::factory()->student()->inProgress()->create();
        $otherStudent = User::factory()->student()->inProgress()->create();

        $this->actingAs($admin)
            ->post(route('admin.announcements.store'), [
                'title' => '個別フォロー連絡',
                'body' => "個別メッセージの全文です。\n改行も含まれます。",
                'target_type' => AnnouncementTargetType::User->value,
                'target_user_id' => $targetStudent->id,
            ])
            ->assertRedirect();

        /** @var DatabaseNotification $notification */
        $notification = $targetStudent->notifications()->firstOrFail();

        $this->actingAs($otherStudent)
            ->get(route('notifications.show', $notification))
            ->assertForbidden();

        $this->actingAs($targetStudent)
            ->post(route('notifications.markAsRead', $notification))
            ->assertRedirect(route('notifications.show', $notification));

        $this->actingAs($targetStudent)
            ->get(route('notifications.show', $notification))
            ->assertOk()
            ->assertSee('個別フォロー連絡')
            ->assertSee('個別メッセージの全文です。');

        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_non_admin_cannot_access_admin_announcements(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();

        $this->actingAs($student)
            ->get(route('admin.announcements.index'))
            ->assertForbidden();

        $this->actingAs($coach)
            ->get(route('admin.announcements.index'))
            ->assertForbidden();
    }
}
