<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Plan;

use App\Enums\PlanStatus;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPlanTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_list_filter_and_crud_plans(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $draftPlan = Plan::factory()->create([
            'name' => 'ライト1ヶ月プラン',
            'status' => PlanStatus::Draft,
        ]);
        $publishedPlan = Plan::factory()->create([
            'name' => 'スタンダード3ヶ月プラン',
            'status' => PlanStatus::Published,
        ]);

        // 一覧・キーワード検索・ステータス絞り込み
        $this->actingAs($admin)
            ->get(route('admin.plans.index'))
            ->assertOk()
            ->assertSee('ライト1ヶ月プラン')
            ->assertSee('スタンダード3ヶ月プラン');

        $this->actingAs($admin)
            ->get(route('admin.plans.index', ['keyword' => 'スタンダード', 'status' => PlanStatus::Published->value]))
            ->assertOk()
            ->assertSee('スタンダード3ヶ月プラン')
            ->assertDontSee('ライト1ヶ月プラン');

        // 新規作成（初期状態は下書き）
        $this->actingAs($admin)
            ->post(route('admin.plans.store'), [
                'name' => 'プレミアム6ヶ月プラン',
                'description' => '長期集中サポートプラン',
                'duration_days' => 180,
                'default_meeting_quota' => 24,
                'sort_order' => 10,
            ])
            ->assertRedirect();

        $created = Plan::query()->where('name', 'プレミアム6ヶ月プラン')->firstOrFail();
        $this->assertSame(PlanStatus::Draft, $created->status);
        $this->assertSame($admin->id, $created->created_by_user_id);

        // 編集（状態は変更しない）
        $this->actingAs($admin)
            ->put(route('admin.plans.update', $created), [
                'name' => 'プレミアム6ヶ月プラン改',
                'description' => '更新後説明文',
                'duration_days' => 200,
                'default_meeting_quota' => 30,
                'sort_order' => 20,
            ])
            ->assertRedirect(route('admin.plans.show', $created));

        $this->assertDatabaseHas('plans', [
            'id' => $created->id,
            'name' => 'プレミアム6ヶ月プラン改',
            'duration_days' => 200,
            'default_meeting_quota' => 30,
            'status' => PlanStatus::Draft->value,
        ]);

        // 受講者未紐づきの下書きプランは物理削除可能
        $this->actingAs($admin)
            ->delete(route('admin.plans.destroy', $draftPlan))
            ->assertRedirect(route('admin.plans.index'));

        $this->assertDatabaseMissing('plans', ['id' => $draftPlan->id]);
    }

    public function test_admin_can_transition_lifecycle_and_delete_guard_protects_referenced_or_active_plans(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $plan = Plan::factory()->create(['status' => PlanStatus::Draft]);

        // 下書き -> アーカイブ（不正順序）は 403
        $this->actingAs($admin)
            ->post(route('admin.plans.archive', $plan))
            ->assertForbidden();

        // 下書き -> 公開中
        $this->actingAs($admin)
            ->post(route('admin.plans.publish', $plan))
            ->assertRedirect(route('admin.plans.show', $plan));
        $this->assertSame(PlanStatus::Published, $plan->fresh()->status);

        // 公開中は削除不可（403）
        $this->actingAs($admin)
            ->delete(route('admin.plans.destroy', $plan))
            ->assertForbidden();

        // 公開中 -> アーカイブ
        $this->actingAs($admin)
            ->post(route('admin.plans.archive', $plan))
            ->assertRedirect(route('admin.plans.show', $plan));
        $this->assertSame(PlanStatus::Archived, $plan->fresh()->status);

        // アーカイブ中も削除不可（403）
        $this->actingAs($admin)
            ->delete(route('admin.plans.destroy', $plan))
            ->assertForbidden();

        // アーカイブ -> 公開中（直接遷移不可）は 403
        $this->actingAs($admin)
            ->post(route('admin.plans.publish', $plan))
            ->assertForbidden();

        // アーカイブ -> 下書き戻し
        $this->actingAs($admin)
            ->post(route('admin.plans.unarchive', $plan))
            ->assertRedirect(route('admin.plans.show', $plan));
        $this->assertSame(PlanStatus::Draft, $plan->fresh()->status);

        // 下書きでも受講者が紐づいている場合は削除不可（403）
        User::factory()->student()->inProgress()->create(['plan_id' => $plan->id]);

        $this->actingAs($admin)
            ->delete(route('admin.plans.destroy', $plan))
            ->assertForbidden();
        $this->assertDatabaseHas('plans', ['id' => $plan->id]);
    }

    public function test_non_admin_cannot_access_plan_management(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $plan = Plan::factory()->create();

        foreach ([$student, $coach] as $user) {
            $this->actingAs($user)
                ->get(route('admin.plans.index'))
                ->assertForbidden();

            $this->actingAs($user)
                ->get(route('admin.plans.show', $plan))
                ->assertForbidden();
        }
    }
}
