<?php

declare(strict_types=1);

namespace Tests\Feature\Http\QaBoard;

use App\Enums\CertificationStatus;
use App\Enums\QaThreadStatus;
use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class QaBoardTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_can_view_published_threads_and_search_including_replies(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $publishedCert = Certification::factory()->published()->create(['name' => '基本情報']);
        $unpublishedCert = Certification::factory()->create(['status' => CertificationStatus::Draft, 'name' => '非公開資格']);

        $threadByTitle = QaThread::factory()->create([
            'certification_id' => $publishedCert->id,
            'title' => 'アルゴリズムの計算量について',
            'body' => '本文A',
        ]);
        $threadByReply = QaThread::factory()->create([
            'certification_id' => $publishedCert->id,
            'title' => 'データベース設計の質問',
            'body' => '本文B',
        ]);
        QaReply::factory()->create([
            'qa_thread_id' => $threadByReply->id,
            'body' => '回答にだけ含まれるキーワード正規化の説明',
        ]);
        $hiddenThread = QaThread::factory()->create([
            'certification_id' => $unpublishedCert->id,
            'title' => '公開停止資格のスレッド',
        ]);

        $this->actingAs($student)
            ->get(route('qa-board.index'))
            ->assertOk()
            ->assertSee('アルゴリズムの計算量について')
            ->assertSee('データベース設計の質問')
            ->assertDontSee('公開停止資格のスレッド');

        $this->actingAs($student)
            ->get(route('qa-board.index', ['keyword' => '正規化']))
            ->assertOk()
            ->assertSee('データベース設計の質問')
            ->assertDontSee('アルゴリズムの計算量について');

        $this->actingAs($student)
            ->get(route('qa-board.show', $hiddenThread))
            ->assertNotFound();
    }

    public function test_student_can_crud_own_thread_and_toggle_resolved_status(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $otherStudent = User::factory()->student()->inProgress()->create();
        $cert = Certification::factory()->published()->create();

        $this->actingAs($student)
            ->post(route('qa-board.store'), [
                'certification_id' => $cert->id,
                'title' => '新規質問タイトル',
                'body' => '新規質問の本文です',
            ])
            ->assertRedirect();

        $thread = QaThread::firstOrFail();
        $this->assertSame($student->id, $thread->user_id);
        $this->assertSame(QaThreadStatus::Open, $thread->status);

        $this->actingAs($otherStudent)
            ->patch(route('qa-board.update', $thread), [
                'title' => '不正更新',
                'body' => '不正更新本文',
            ])
            ->assertForbidden();

        $this->actingAs($student)
            ->post(route('qa-board.resolve', $thread))
            ->assertRedirect(route('qa-board.show', $thread));

        $thread->refresh();
        $this->assertSame(QaThreadStatus::Resolved, $thread->status);
        $this->assertNotNull($thread->resolved_at);

        $this->actingAs($student)
            ->patch(route('qa-board.update', $thread), [
                'title' => '解決後の編集タイトル',
                'body' => '解決後の編集本文',
            ])
            ->assertRedirect(route('qa-board.show', $thread));

        $this->assertDatabaseHas('qa_threads', [
            'id' => $thread->id,
            'title' => '解決後の編集タイトル',
        ]);

        $this->actingAs($student)
            ->post(route('qa-board.unresolve', $thread))
            ->assertRedirect(route('qa-board.show', $thread));

        $this->assertSame(QaThreadStatus::Open, $thread->fresh()->status);

        $this->actingAs($student)
            ->delete(route('qa-board.destroy', $thread))
            ->assertRedirect(route('qa-board.index'));

        $this->assertDatabaseMissing('qa_threads', ['id' => $thread->id]);
    }

    public function test_author_cannot_delete_thread_with_replies(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->create(['user_id' => $student->id]);
        QaReply::factory()->create(['qa_thread_id' => $thread->id]);

        $this->actingAs($student)
            ->delete(route('qa-board.destroy', $thread))
            ->assertRedirect(route('qa-board.show', $thread))
            ->assertSessionHas('error', '回答が付いているスレッドは削除できません。');

        $this->assertDatabaseHas('qa_threads', ['id' => $thread->id]);
    }

    public function test_coach_can_only_access_assigned_certifications_and_post_replies(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $assignedCert = Certification::factory()->published()->create();
        $otherCert = Certification::factory()->published()->create();

        $assignedCert->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $assignedThread = QaThread::factory()->create([
            'certification_id' => $assignedCert->id,
            'title' => '担当資格の質問',
        ]);
        $otherThread = QaThread::factory()->create([
            'certification_id' => $otherCert->id,
            'title' => '担当外資格の質問',
        ]);

        $this->actingAs($coach)
            ->get(route('qa-board.index'))
            ->assertOk()
            ->assertSee('担当資格の質問')
            ->assertDontSee('担当外資格の質問');

        $this->actingAs($coach)
            ->get(route('qa-board.create'))
            ->assertForbidden();

        $this->actingAs($coach)
            ->get(route('qa-board.show', $otherThread))
            ->assertForbidden();

        $this->actingAs($coach)
            ->post(route('qa-board.replies.store', $otherThread), ['body' => '回答'])
            ->assertForbidden();

        $this->actingAs($coach)
            ->post(route('qa-board.replies.store', $assignedThread), ['body' => 'コーチからの回答'])
            ->assertRedirect(route('qa-board.show', $assignedThread));

        $reply = QaReply::firstOrFail();

        $this->actingAs($coach)
            ->patch(route('qa-board.replies.update', ['thread' => $assignedThread, 'reply' => $reply]), [
                'body' => 'コーチの編集済回答',
            ])
            ->assertRedirect(route('qa-board.show', $assignedThread));

        $this->assertDatabaseHas('qa_replies', [
            'id' => $reply->id,
            'body' => 'コーチの編集済回答',
        ]);

        $this->actingAs($coach)
            ->delete(route('qa-board.replies.destroy', ['thread' => $assignedThread, 'reply' => $reply]))
            ->assertRedirect(route('qa-board.show', $assignedThread));

        $this->assertDatabaseMissing('qa_replies', ['id' => $reply->id]);
    }

    public function test_graduated_user_cannot_access_qa_board(): void
    {
        $graduatedStudent = User::factory()->student()->graduated()->create();

        $this->actingAs($graduatedStudent)
            ->get(route('qa-board.index'))
            ->assertForbidden();
    }
}
