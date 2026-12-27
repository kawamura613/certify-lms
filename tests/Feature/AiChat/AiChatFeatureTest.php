<?php

declare(strict_types=1);

namespace Tests\Feature\AiChat;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Models\AiChatConversation;
use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Models\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiChatFeatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_access_control_by_role_status_and_feature_switch(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $graduated = User::factory()->student()->graduated()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $admin = User::factory()->admin()->inProgress()->create();
        // 学習中受講生はアクセス可
        $this->actingAs($student)->get(route('ai-chat.index'))->assertOk();
        // 卒業生・コーチ・管理者は拒否
        $this->actingAs($graduated)->get(route('ai-chat.index'))->assertForbidden();
        $this->actingAs($coach)->get(route('ai-chat.index'))->assertForbidden();
        $this->actingAs($admin)->get(route('ai-chat.index'))->assertForbidden();
        // 機能スイッチ OFF で 404
        config(['ai-chat.enabled' => false]);
        $this->actingAs($student)->get(route('ai-chat.index'))->assertNotFound();
    }

    public function test_conversation_lifecycle_and_gemini_reply_with_metadata(): void
    {
        config([
            'ai-chat.enabled' => true,
            'ai-chat.gemini.api_key' => 'test-gemini-key',
            'ai-chat.gemini.model' => 'gemini-2.5-flash',
            'ai-chat.auto_title' => true,
        ]);
        Http::fake([
            'googleapis.com*' => Http::sequence()
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => '正規化とはデータの重複を排除する設計手法です。']]],
                    ]],
                    'usageMetadata' => [
                        'promptTokenCount' => 42,
                        'candidatesTokenCount' => 88,
                    ],
                ], 200)
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => 'データベース正規化の基本']]],
                    ]],
                ], 200),
        ]);
        $student = User::factory()->student()->inProgress()->create();
        $otherStudent = User::factory()->student()->inProgress()->create();
        // 1. 会話新規作成
        $createRes = $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), [
            'source' => 'widget',
        ]);
        $createRes->assertCreated();
        $convId = $createRes->json('conversation.id');
        $conversation = AiChatConversation::findOrFail($convId);
        // 2. 他受講生からは閲覧・編集・削除・送信すべて 403
        $this->actingAs($otherStudent)->getJson(route('ai-chat.conversations.show', $conversation))->assertForbidden();
        $this->actingAs($otherStudent)->patchJson(route('ai-chat.conversations.update', $conversation), ['title' => '乗っ取り'])->assertForbidden();
        $this->actingAs($otherStudent)->deleteJson(route('ai-chat.conversations.destroy', $conversation))->assertForbidden();
        $this->actingAs($otherStudent)->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => '不正送信'])->assertForbidden();
        // 3. メッセージ送信 → Gemini 応答 + メタデータ保存 + タイトル自動更新
        $msgRes = $this->actingAs($student)->postJson(route('ai-chat.conversations.messages.store', $conversation), [
            'content' => 'データベースの正規化とは何ですか？',
        ]);
        $msgRes->assertCreated();
        $msgRes->assertJsonPath('assistant_message.content', '正規化とはデータの重複を排除する設計手法です。');
        $msgRes->assertJsonPath('conversation.title', 'データベース正規化の基本');
        $assistantMsg = $conversation->messages()->where('role', AiChatMessageRole::Assistant->value)->firstOrFail();
        $this->assertSame(AiChatMessageStatus::Completed, $assistantMsg->status);
        $this->assertSame(42, $assistantMsg->input_tokens);
        $this->assertSame(88, $assistantMsg->output_tokens);
        $this->assertNotNull($assistantMsg->response_time_ms);
        // 4. 手動タイトル編集
        $this->actingAs($student)
            ->patch(route('ai-chat.conversations.update', $conversation), ['title' => '第1正規形〜第3正規形メモ'])
            ->assertRedirect();
        $this->assertSame('第1正規形〜第3正規形メモ', $conversation->fresh()->title);
        // 5. 会話削除
        $this->actingAs($student)
            ->delete(route('ai-chat.conversations.destroy', $conversation))
            ->assertRedirect(route('ai-chat.index'));
        $this->assertDatabaseMissing('ai_chat_conversations', ['id' => $convId]);
    }

    public function test_section_context_reuses_existing_conversation(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        Enrollment::factory()->learning()->create([
            'user_id' => $student->id,
            'certification_id' => $cert->id,
        ]);
        $part = Part::factory()->for($cert)->published()->create();
        $chapter = Chapter::factory()->for($part)->published()->create();
        $section = Section::factory()->for($chapter)->published()->create(['title' => 'TCP/IPの基礎']);
        // 1 回目: 新規作成 (201)
        $first = $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), [
            'section_id' => $section->id,
            'source' => 'widget',
        ]);
        $first->assertCreated();
        // 2 回目: 同じ Section からは既存会話を再利用 (200)
        $second = $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), [
            'section_id' => $section->id,
            'source' => 'widget',
        ]);
        $second->assertOk();
        $this->assertSame($first->json('conversation.id'), $second->json('conversation.id'));
        $this->assertDatabaseCount('ai_chat_conversations', 1);
    }

    public function test_upstream_failure_preserves_user_message_and_daily_rate_limit_enforced(): void
    {
        config([
            'ai-chat.enabled' => true,
            'ai-chat.gemini.api_key' => 'test-gemini-key',
            'ai-chat.daily_message_limit' => 2,
        ]);
        Http::fake([
            'googleapis.com*' => Http::response(['error' => 'Service Unavailable'], 503),
        ]);
        $student = User::factory()->student()->inProgress()->create();
        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => 'テスト会話',
            'last_message_at' => now(),
        ]);
        // 1 回目失敗: 502 を返すがユーザーメッセージは履歴に残る
        $res1 = $this->actingAs($student)->postJson(route('ai-chat.conversations.messages.store', $conversation), [
            'content' => '1回目の質問',
        ]);
        $res1->assertStatus(502);
        $this->assertDatabaseHas('ai_chat_messages', [
            'conversation_id' => $conversation->id,
            'role' => 'user',
            'content' => '1回目の質問',
        ]);
        $this->assertDatabaseHas('ai_chat_messages', [
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
            'status' => 'error',
        ]);
        // 2 回目失敗（失敗分も日次カウントに含める）
        $this->actingAs($student)->postJson(route('ai-chat.conversations.messages.store', $conversation), [
            'content' => '2回目の質問',
        ])->assertStatus(502);
        // 3 回目は日次上限 (2回) 超過で 429
        $this->actingAs($student)->postJson(route('ai-chat.conversations.messages.store', $conversation), [
            'content' => '3回目の質問',
        ])->assertStatus(429);
    }
}
