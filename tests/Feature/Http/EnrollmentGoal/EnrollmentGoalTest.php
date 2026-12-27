<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentGoal;

use App\Enums\EnrollmentStatus;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class EnrollmentGoalTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_can_crud_and_toggle_achieve_on_own_enrollment_goals(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($cert)->create([
            'status' => EnrollmentStatus::Learning,
        ]);

        // 追加
        $this->actingAs($student)
            ->post(route('enrollments.goals.store', $enrollment), [
                'title' => '過去問を3周する',
                'target_date' => now()->addWeeks(2)->toDateString(),
                'description' => '解説までしっかり読む',
            ])
            ->assertRedirect(route('enrollments.show', $enrollment));

        $goal = EnrollmentGoal::firstOrFail();
        $this->assertSame('過去問を3周する', $goal->title);
        $this->assertNull($goal->achieved_at);

        // 編集画面表示＆更新
        $this->actingAs($student)
            ->get(route('enrollment-goals.edit', $goal))
            ->assertOk()
            ->assertSee('過去問を3周する');

        $this->actingAs($student)
            ->patch(route('enrollment-goals.update', $goal), [
                'title' => '過去問を5周する',
                'target_date' => now()->addWeeks(3)->toDateString(),
                'description' => '更新後の詳細',
            ])
            ->assertRedirect(route('enrollments.show', $enrollment));

        $this->assertDatabaseHas('enrollment_goals', [
            'id' => $goal->id,
            'title' => '過去問を5周する',
        ]);

        // 達成マーク
        $this->actingAs($student)
            ->post(route('enrollment-goals.markAchieved', $goal))
            ->assertRedirect(route('enrollments.show', $enrollment));

        $this->assertNotNull($goal->fresh()->achieved_at);

        // 達成解除
        $this->actingAs($student)
            ->delete(route('enrollment-goals.unmarkAchieved', $goal))
            ->assertRedirect(route('enrollments.show', $enrollment));

        $this->assertNull($goal->fresh()->achieved_at);

        // 削除
        $this->actingAs($student)
            ->delete(route('enrollment-goals.destroy', $goal))
            ->assertRedirect(route('enrollments.show', $enrollment));

        $this->assertDatabaseMissing('enrollment_goals', ['id' => $goal->id]);
    }

    public function test_coach_admin_and_other_student_cannot_mutate_goals(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $owner = User::factory()->student()->inProgress()->create();
        $otherStudent = User::factory()->student()->inProgress()->create();

        $cert = Certification::factory()->published()->create();
        $cert->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $enrollment = Enrollment::factory()->for($owner)->for($cert)->create([
            'status' => EnrollmentStatus::Learning,
        ]);
        $goal = EnrollmentGoal::create([
            'enrollment_id' => $enrollment->id,
            'title' => '模試で80点取る',
        ]);

        // コーチ・管理者は詳細画面で目標を閲覧できるが、追加・編集・達成・削除は 403
        foreach ([$coach, $admin] as $viewer) {
            $this->actingAs($viewer)
                ->get(route('enrollments.show', $enrollment))
                ->assertOk()
                ->assertSee('模試で80点取る');

            $this->actingAs($viewer)
                ->post(route('enrollments.goals.store', $enrollment), ['title' => '不正追加'])
                ->assertForbidden();

            $this->actingAs($viewer)
                ->patch(route('enrollment-goals.update', $goal), ['title' => '不正更新'])
                ->assertForbidden();

            $this->actingAs($viewer)
                ->post(route('enrollment-goals.markAchieved', $goal))
                ->assertForbidden();

            $this->actingAs($viewer)
                ->delete(route('enrollment-goals.destroy', $goal))
                ->assertForbidden();
        }

        // 他受講生もすべて 403
        $this->actingAs($otherStudent)
            ->post(route('enrollments.goals.store', $enrollment), ['title' => '他人追加'])
            ->assertForbidden();

        $this->actingAs($otherStudent)
            ->patch(route('enrollment-goals.update', $goal), ['title' => '他人更新'])
            ->assertForbidden();

        $this->actingAs($otherStudent)
            ->delete(route('enrollment-goals.destroy', $goal))
            ->assertForbidden();
    }
}
