<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationApiTest extends TestCase
{
    use RefreshDatabase;

    private function createNotification(User $user, array $data = [], bool $read = false): DatabaseNotification
    {
        return DatabaseNotification::create([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\TestNotification',
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'data' => array_merge([
                'title' => 'テスト通知',
                'message' => '本文テキスト',
                'url' => '/dashboard',
            ], $data),
            'read_at' => $read ? now() : null,
        ]);
    }

    public function test_unauthenticated_request_is_rejected_with_401(): void
    {
        $this->getJson('/api/v1/notifications')->assertUnauthorized();
        $this->postJson('/api/v1/notifications/read-all')->assertUnauthorized();
    }

    public function test_sanctum_csrf_cookie_endpoint_returns_204(): void
    {
        $this->get('/sanctum/csrf-cookie')->assertNoContent();
    }

    public function test_index_returns_only_authenticated_users_notifications(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $other = User::factory()->student()->inProgress()->create();

        $ownUnread = $this->createNotification($student, ['title' => '自分の未読'], false);
        $ownRead = $this->createNotification($student, ['title' => '自分の既読'], true);
        $this->createNotification($other, ['title' => '他人の通知'], false);

        $res = $this->actingAs($student)->getJson('/api/v1/notifications');

        $res->assertOk();
        $res->assertJsonPath('unread_count', 1);
        $res->assertJsonCount(2, 'notifications');
        $ids = collect($res->json('notifications'))->pluck('id')->all();
        $this->assertContains($ownUnread->id, $ids);
        $this->assertContains($ownRead->id, $ids);
    }

    public function test_mark_as_read_marks_own_notification_and_blocks_others(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $other = User::factory()->student()->inProgress()->create();

        $own = $this->createNotification($student, ['url' => '/enrollments'], false);
        $others = $this->createNotification($other, ['url' => '/enrollments'], false);

        // 他人の通知は 403
        $this->actingAs($student)
            ->postJson("/api/v1/notifications/{$others->id}/read")
            ->assertForbidden();

        // 自分の通知は既読化されて残数 0 になる
        $res = $this->actingAs($student)
            ->postJson("/api/v1/notifications/{$own->id}/read");

        $res->assertOk();
        $res->assertJsonPath('unread_count', 0);
        $res->assertJsonPath('redirect_url', '/enrollments');
        $this->assertNotNull($own->fresh()->read_at);
    }

    public function test_mark_all_as_read_marks_all_unread_notifications(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $this->createNotification($student, [], false);
        $this->createNotification($student, [], false);

        $res = $this->actingAs($student)->postJson('/api/v1/notifications/read-all');

        $res->assertOk();
        $res->assertJsonPath('unread_count', 0);
        $this->assertSame(0, $student->unreadNotifications()->count());
    }

    public function test_topbar_hides_notification_popover_for_admin_and_shows_for_student_and_coach(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();

        $this->actingAs($admin)
            ->get(route('dashboard.index'))
            ->assertOk()
            ->assertDontSee('data-notification-popover-trigger', false);

        $this->actingAs($student)
            ->get(route('dashboard.index'))
            ->assertOk()
            ->assertSee('data-notification-popover-trigger', false);

        $this->actingAs($coach)
            ->get(route('dashboard.index'))
            ->assertOk()
            ->assertSee('data-notification-popover-trigger', false);
    }
}
