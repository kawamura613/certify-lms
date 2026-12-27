<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingPack;

use App\Enums\MeetingPackStatus;
use App\Models\MeetingPack;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminMeetingPackTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_list_filter_and_crud_meeting_packs(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $draftPack = MeetingPack::factory()->create([
            'name' => 'お試し3回パック',
            'status' => MeetingPackStatus::Draft,
        ]);
        $publishedPack = MeetingPack::factory()->create([
            'name' => '集中10回パック',
            'status' => MeetingPackStatus::Published,
        ]);

        // 一覧・キーワード検索・ステータス絞り込み
        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.index'))
            ->assertOk()
            ->assertSee('お試し3回パック')
            ->assertSee('集中10回パック');

        $this->actingAs($admin)
            ->get(route('admin.meeting-packs.index', ['keyword' => '集中', 'status' => MeetingPackStatus::Published->value]))
            ->assertOk()
            ->assertSee('集中10回パック')
            ->assertDontSee('お試し3回パック');

        // 新規作成（初期状態は下書き）
        $this->actingAs($admin)
            ->post(route('admin.meeting-packs.store'), [
                'name' => '新規5回パック',
                'description' => 'テスト説明文',
                'meeting_count' => 5,
                'price' => 15000,
                'stripe_price_id' => 'price_test_123',
                'sort_order' => 10,
            ])
            ->assertRedirect();

        $created = MeetingPack::query()->where('name', '新規5回パック')->firstOrFail();
        $this->assertSame(MeetingPackStatus::Draft, $created->status);
        $this->assertSame($admin->id, $created->created_by_user_id);

        // 編集（状態は変更しない）
        $this->actingAs($admin)
            ->patch(route('admin.meeting-packs.update', $created), [
                'name' => '更新後5回パック',
                'description' => '更新後説明文',
                'meeting_count' => 6,
                'price' => 18000,
                'stripe_price_id' => 'price_test_456',
                'sort_order' => 20,
            ])
            ->assertRedirect(route('admin.meeting-packs.show', $created));

        $this->assertDatabaseHas('meeting_packs', [
            'id' => $created->id,
            'name' => '更新後5回パック',
            'meeting_count' => 6,
            'price' => 18000,
            'status' => MeetingPackStatus::Draft->value,
        ]);

        // 下書き状態は物理削除可能
        $this->actingAs($admin)
            ->delete(route('admin.meeting-packs.destroy', $draftPack))
            ->assertRedirect(route('admin.meeting-packs.index'));

        $this->assertDatabaseMissing('meeting_packs', ['id' => $draftPack->id]);
    }

    public function test_admin_can_transition_lifecycle_and_invalid_transitions_are_forbidden(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $pack = MeetingPack::factory()->create(['status' => MeetingPackStatus::Draft]);

        // 下書き -> アーカイブ（不正順序）は 403
        $this->actingAs($admin)
            ->post(route('admin.meeting-packs.archive', $pack))
            ->assertForbidden();

        // 下書き -> 公開中
        $this->actingAs($admin)
            ->post(route('admin.meeting-packs.publish', $pack))
            ->assertRedirect(route('admin.meeting-packs.show', $pack));
        $this->assertSame(MeetingPackStatus::Published, $pack->fresh()->status);

        // 公開中は削除不可（403）
        $this->actingAs($admin)
            ->delete(route('admin.meeting-packs.destroy', $pack))
            ->assertForbidden();
        $this->assertDatabaseHas('meeting_packs', ['id' => $pack->id]);

        // 公開中 -> アーカイブ
        $this->actingAs($admin)
            ->post(route('admin.meeting-packs.archive', $pack))
            ->assertRedirect(route('admin.meeting-packs.show', $pack));
        $this->assertSame(MeetingPackStatus::Archived, $pack->fresh()->status);

        // アーカイブ -> 公開中（直接は不可、下書き戻しが必要）は 403
        $this->actingAs($admin)
            ->post(route('admin.meeting-packs.publish', $pack))
            ->assertForbidden();

        // アーカイブ -> 下書き戻し -> 物理削除可能
        $this->actingAs($admin)
            ->post(route('admin.meeting-packs.unarchive', $pack))
            ->assertRedirect(route('admin.meeting-packs.show', $pack));
        $this->assertSame(MeetingPackStatus::Draft, $pack->fresh()->status);

        $this->actingAs($admin)
            ->delete(route('admin.meeting-packs.destroy', $pack))
            ->assertRedirect(route('admin.meeting-packs.index'));
        $this->assertDatabaseMissing('meeting_packs', ['id' => $pack->id]);
    }

    public function test_non_admin_cannot_access_meeting_pack_management(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $pack = MeetingPack::factory()->create();

        foreach ([$student, $coach] as $user) {
            $this->actingAs($user)
                ->get(route('admin.meeting-packs.index'))
                ->assertForbidden();

            $this->actingAs($user)
                ->get(route('admin.meeting-packs.show', $pack))
                ->assertForbidden();
        }
    }
}
