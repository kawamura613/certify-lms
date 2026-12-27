<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EnrollmentNoteTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, UserStatus $status = UserStatus::InProgress): User
    {
        return User::factory()->create([
            'role' => $role,
            'status' => $status,
        ]);
    }

    public function test_assigned_coach_can_create_note_on_enrollment(): void
    {
        $coach = $this->createUser(UserRole::Coach);
        $student = $this->createUser(UserRole::Student);
        $certification = Certification::factory()->create();
        $coach->assignedCertifications()->attach($certification->id, [
            'assigned_by_user_id' => $this->createUser(UserRole::Admin)->id,
            'assigned_at' => now(),
        ]);
        $enrollment = Enrollment::factory()->create([
            'user_id' => $student->id,
            'certification_id' => $certification->id,
        ]);

        $response = $this->actingAs($coach)->post(route('enrollments.notes.store', $enrollment), [
            'body' => '次回面談で模試の復習状況をヒアリングする',
        ]);

        $response->assertRedirect(route('enrollments.show', $enrollment));
        $this->assertDatabaseHas('enrollment_notes', [
            'enrollment_id' => $enrollment->id,
            'author_id' => $coach->id,
            'body' => '次回面談で模試の復習状況をヒアリングする',
        ]);
    }

    public function test_unassigned_coach_cannot_create_note(): void
    {
        $unassignedCoach = $this->createUser(UserRole::Coach);
        $student = $this->createUser(UserRole::Student);
        $enrollment = Enrollment::factory()->create([
            'user_id' => $student->id,
        ]);

        $response = $this->actingAs($unassignedCoach)->post(route('enrollments.notes.store', $enrollment), [
            'body' => '担当外コーチのメモ',
        ]);

        $response->assertForbidden();
        $this->assertDatabaseCount('enrollment_notes', 0);
    }

    public function test_student_cannot_create_update_or_delete_notes(): void
    {
        $student = $this->createUser(UserRole::Student);
        $admin = $this->createUser(UserRole::Admin);
        $enrollment = Enrollment::factory()->create(['user_id' => $student->id]);
        $note = EnrollmentNote::create([
            'enrollment_id' => $enrollment->id,
            'author_id' => $admin->id,
            'body' => '管理者メモ',
        ]);

        $this->actingAs($student)
            ->post(route('enrollments.notes.store', $enrollment), ['body' => '不正作成'])
            ->assertForbidden();

        $this->actingAs($student)
            ->get(route('enrollment-notes.edit', $note))
            ->assertForbidden();

        $this->actingAs($student)
            ->patch(route('enrollment-notes.update', $note), ['body' => '不正更新'])
            ->assertForbidden();

        $this->actingAs($student)
            ->delete(route('enrollment-notes.destroy', $note))
            ->assertForbidden();
    }

    public function test_coach_can_only_edit_and_delete_own_notes_while_admin_can_manage_all(): void
    {
        $admin = $this->createUser(UserRole::Admin);
        $coachA = $this->createUser(UserRole::Coach);
        $coachB = $this->createUser(UserRole::Coach);
        $certification = Certification::factory()->create();

        foreach ([$coachA, $coachB] as $coach) {
            $coach->assignedCertifications()->attach($certification->id, [
                'assigned_by_user_id' => $admin->id,
                'assigned_at' => now(),
            ]);
        }

        $enrollment = Enrollment::factory()->create(['certification_id' => $certification->id]);
        $noteByCoachA = EnrollmentNote::create([
            'enrollment_id' => $enrollment->id,
            'author_id' => $coachA->id,
            'body' => 'コーチAのメモ',
        ]);

        // コーチBはコーチAのメモを編集・削除できない
        $this->actingAs($coachB)->get(route('enrollment-notes.edit', $noteByCoachA))->assertForbidden();
        $this->actingAs($coachB)->patch(route('enrollment-notes.update', $noteByCoachA), ['body' => '書き換え'])->assertForbidden();
        $this->actingAs($coachB)->delete(route('enrollment-notes.destroy', $noteByCoachA))->assertForbidden();

        // コーチAは自分のメモを更新できる
        $this->actingAs($coachA)
            ->patch(route('enrollment-notes.update', $noteByCoachA), ['body' => 'コーチAの更新メモ'])
            ->assertRedirect(route('enrollments.show', $enrollment));
        $this->assertDatabaseHas('enrollment_notes', ['id' => $noteByCoachA->id, 'body' => 'コーチAの更新メモ']);

        // 管理者は他人のメモも更新・削除できる
        $this->actingAs($admin)
            ->patch(route('enrollment-notes.update', $noteByCoachA), ['body' => '管理者による是正'])
            ->assertRedirect(route('enrollments.show', $enrollment));
        $this->assertDatabaseHas('enrollment_notes', ['id' => $noteByCoachA->id, 'body' => '管理者による是正']);

        $this->actingAs($admin)
            ->delete(route('enrollment-notes.destroy', $noteByCoachA))
            ->assertRedirect(route('enrollments.show', $enrollment));
        $this->assertDatabaseMissing('enrollment_notes', ['id' => $noteByCoachA->id]);
    }

    public function test_body_validation_rules(): void
    {
        $admin = $this->createUser(UserRole::Admin);
        $enrollment = Enrollment::factory()->create();

        // 空文字はエラー
        $this->actingAs($admin)
            ->post(route('enrollments.notes.store', $enrollment), ['body' => ''])
            ->assertSessionHasErrors(['body']);

        // 2001文字はエラー
        $this->actingAs($admin)
            ->post(route('enrollments.notes.store', $enrollment), ['body' => str_repeat('あ', 2001)])
            ->assertSessionHasErrors(['body']);
    }
}
