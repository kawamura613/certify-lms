<?php

declare(strict_types=1);

namespace Tests\Feature\ExternalApi;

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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('external-api')]
class GeminiChatMockTest extends TestCase
{
    use RefreshDatabase;

    public function test_prompt_structure_includes_certification_section_and_conversation_history(): void
    {
        config([
            'ai-chat.enabled' => true,
            'ai-chat.gemini.api_key' => 'test-gemini-key',
            'ai-chat.gemini.model' => 'gemini-2.5-flash',
            'ai-chat.auto_title' => false,
        ]);

        Http::fake([
            'https://googleapis.com*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => 'インデックスはB+木構造で検索を高速化します。']]],
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 120,
                    'candidatesTokenCount' => 65,
                ],
            ], 200),
        ]);

        $student = User::factory()->student()->inProgress()->create();
        $cert = Certification::factory()->published()->create(['name' => '応用情報技術者試験']);
        $enrollment = Enrollment::factory()->learning()->create([
            'user_id' => $student->id,
            'certification_id' => $cert->id,
        ]);
        $part = Part::factory()->for($cert)->published()->create();
        $chapter = Chapter::factory()->for($part)->published()->create();
        $section = Section::factory()->for($chapter)->published()->create([
            'title' => 'データベースのインデックス設計',
            'body' => 'B+木インデックスは範囲検索に優れたデータ構造です。',
        ]);

        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'enrollment_id' => $enrollment->id,
            'section_id' => $section->id,
            'title' => 'インデックス相談',
            'last_message_at' => now(),
        ]);

        $conversation->messages()->create([
            'role' => AiChatMessageRole::User->value,
            'status' => AiChatMessageStatus::Completed->value,
            'content' => '前の質問です',
            'created_at' => now()->subMinutes(2),
        ]);
        $conversation->messages()->create([
            'role' => AiChatMessageRole::Assistant->value,
            'status' => AiChatMessageStatus::Completed->value,
            'content' => '前の回答です',
            'created_at' => now()->subMinute(),
        ]);

        $this->actingAs($student)
            ->postJson(route('ai-chat.conversations.messages.store', $conversation), [
                'content' => 'B+木のメリットは何ですか？',
            ])
            ->assertCreated();

        Http::assertSent(function (Request $request): bool {
            $body = $request->data();
            $systemText = (string) data_get($body, 'systemInstruction.parts.0.text', '');
            $contents = data_get($body, 'contents', []);

            $this->assertStringContainsString('応用情報技術者試験', $systemText);
            $this->assertStringContainsString('データベースのインデックス設計', $systemText);
            $this->assertCount(3, $contents);
            $this->assertSame('user', $contents[0]['role']);
            $this->assertSame('model', $contents[1]['role']);
            $this->assertSame('B+木のメリットは何ですか？', $contents[2]['parts'][0]['text']);

            return true;
        });
    }

    public function test_empty_response_and_retry_recovery_after_temporary_error(): void
    {
        config([
            'ai-chat.enabled' => true,
            'ai-chat.gemini.api_key' => 'test-gemini-key',
            'ai-chat.auto_title' => false,
        ]);
        Http::fake([
            'googleapis.com*' => Http::sequence()
            // 1回目: 空応答 (200 だが candidates が空)
                ->push(['candidates' => []], 200)
            // 2回目: 一時的な 503 エラー
                ->push(['error' => 'Temporary overload'], 503)
            // 3回目: 再試行で成功
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [['text' => '再試行で正常に回答できました。']]],
                    ]],
                ], 200),
        ]);
        $student = User::factory()->student()->inProgress()->create();
        $conversation = AiChatConversation::create([
            'user_id' => $student->id,
            'title' => 'リトライ検証',
            'last_message_at' => now(),
        ]);
        // 1回目: 空応答は 502 として処理される
        $this->actingAs($student)
            ->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => '空応答テスト'])
            ->assertStatus(502);
        // 2回目: 503 エラーも 502 として処理され、質問は履歴に残る
        $this->actingAs($student)
            ->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => '再送テスト'])
            ->assertStatus(502);
        // 3回目: 同じ質問の再送で成功
        $this->actingAs($student)
            ->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => '再送テスト'])
            ->assertCreated()
            ->assertJsonPath('assistant_message.content', '再試行で正常に回答できました。');
    }
}
