<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaBoard;

use App\Enums\CertificationStatus;
use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminQaBoardTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_moderate_all_threads_including_unpublished_and_delete_with_replies(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $draftCert = Certification::factory()->create(['status' => CertificationStatus::Draft]);
        $thread = QaThread::factory()->create([
            'certification_id' => $draftCert->id,
            'title' => '非公開資格の不適切スレッド',
        ]);
        $reply = QaReply::factory()->create([
            'qa_thread_id' => $thread->id,
            'body' => '紐づく回答',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.qa-board.index'))
            ->assertOk()
            ->assertSee('非公開資格の不適切スレッド');

        $this->actingAs($admin)
            ->get(route('admin.qa-board.show', $thread))
            ->assertOk()
            ->assertSee('非公開資格の不適切スレッド')
            ->assertSee('紐づく回答');

        $this->actingAs($admin)
            ->delete(route('admin.qa-board.destroy', $thread))
            ->assertRedirect(route('admin.qa-board.index'));

        $this->assertDatabaseMissing('qa_threads', ['id' => $thread->id]);
        $this->assertDatabaseMissing('qa_replies', ['id' => $reply->id]);
    }

    public function test_admin_cannot_post_reply(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $thread = QaThread::factory()->create();

        $this->actingAs($admin)
            ->post(route('qa-board.replies.store', $thread), ['body' => '管理者回答'])
            ->assertForbidden();
    }

    public function test_non_admin_cannot_access_admin_qa_board(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();

        $this->actingAs($student)
            ->get(route('admin.qa-board.index'))
            ->assertForbidden();

        $this->actingAs($coach)
            ->get(route('admin.qa-board.index'))
            ->assertForbidden();
    }
}
