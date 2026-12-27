<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProfileSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(UserRole $role, UserStatus $status = UserStatus::InProgress): User
    {
        return User::factory()->create([
            'role' => $role,
            'status' => $status,
        ]);
    }

    public function test_all_roles_and_graduated_student_can_view_and_update_profile(): void
    {
        $users = [
            $this->createUser(UserRole::Student, UserStatus::InProgress),
            $this->createUser(UserRole::Student, UserStatus::Graduated),
            $this->createUser(UserRole::Coach, UserStatus::InProgress),
            $this->createUser(UserRole::Admin, UserStatus::InProgress),
        ];

        foreach ($users as $user) {
            $this->actingAs($user)
                ->get(route('settings.profile.edit'))
                ->assertOk()
                ->assertSee($user->email);

            $this->actingAs($user)
                ->patch(route('settings.profile.update'), [
                    'name' => '更新後の氏名',
                    'bio' => '新しい自己紹介文です',
                ])
                ->assertRedirect(route('settings.profile.edit'));

            $this->assertDatabaseHas('users', [
                'id' => $user->id,
                'name' => '更新後の氏名',
                'bio' => '新しい自己紹介文です',
            ]);
        }
    }

    public function test_only_coach_can_update_meeting_url(): void
    {
        $coach = $this->createUser(UserRole::Coach);
        $student = $this->createUser(UserRole::Student);

        // コーチは固定面談 URL を更新できる
        $this->actingAs($coach)
            ->patch(route('settings.profile.update'), [
                'name' => $coach->name,
                'bio' => $coach->bio,
                'meeting_url' => 'https://google.com',
            ])
            ->assertRedirect(route('settings.profile.edit'));

        $this->assertDatabaseHas('users', [
            'id' => $coach->id,
            'meeting_url' => 'https://google.com',
        ]);

        // 受講生が meeting_url を送信しても保存されない
        $this->actingAs($student)
            ->patch(route('settings.profile.update'), [
                'name' => $student->name,
                'meeting_url' => 'https://google.com',
            ])
            ->assertRedirect(route('settings.profile.edit'));

        $this->assertDatabaseHas('users', [
            'id' => $student->id,
            'meeting_url' => null,
        ]);
    }

    public function test_user_can_upload_and_delete_avatar(): void
    {
        Storage::fake('public');
        $user = $this->createUser(UserRole::Student);

        // アップロード
        $file = UploadedFile::fake()->image('avatar.png', 200, 200);
        $this->actingAs($user)
            ->post(route('settings.avatar.store'), ['avatar' => $file])
            ->assertRedirect(route('settings.profile.edit'));

        $user->refresh();
        $this->assertNotNull($user->avatar_url);
        $relativePath = str_replace('/storage/', '', $user->avatar_url);
        Storage::disk('public')->assertExists($relativePath);

        // 削除
        $this->actingAs($user)
            ->delete(route('settings.avatar.destroy'))
            ->assertRedirect(route('settings.profile.edit'));

        $user->refresh();
        $this->assertNull($user->avatar_url);
        Storage::disk('public')->assertMissing($relativePath);
    }

    public function test_avatar_validation_rejects_invalid_type_or_oversized_file(): void
    {
        Storage::fake('public');
        $user = $this->createUser(UserRole::Student);

        // PDF など画像以外は拒否
        $pdf = UploadedFile::fake()->create('document.pdf', 100, 'application/pdf');
        $this->actingAs($user)
            ->post(route('settings.avatar.store'), ['avatar' => $pdf])
            ->assertSessionHasErrors(['avatar']);

        // 2MB (2048KB) 超は拒否
        $tooLarge = UploadedFile::fake()->image('large.jpg')->size(3000);
        $this->actingAs($user)
            ->post(route('settings.avatar.store'), ['avatar' => $tooLarge])
            ->assertSessionHasErrors(['avatar']);
    }

    public function test_user_can_update_password_with_valid_current_password(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('old-password'),
        ]);

        // 現在のパスワードが誤っている場合はエラー
        $this->actingAs($user)
            ->put(route('settings.password.update'), [
                'current_password' => 'wrong-password',
                'password' => 'new-password-123',
                'password_confirmation' => 'new-password-123',
            ])
            ->assertSessionHasErrors(['current_password']);

        // 正しい現在のパスワードなら更新成功
        $this->actingAs($user)
            ->put(route('settings.password.update'), [
                'current_password' => 'old-password',
                'password' => 'new-password-123',
                'password_confirmation' => 'new-password-123',
            ])
            ->assertRedirect(route('settings.profile.edit', ['tab' => 'password']));

        $this->assertTrue(Hash::check('new-password-123', $user->fresh()->password));
    }
}
