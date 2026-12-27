<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Exceptions\AiChatUpstreamException;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class GeminiChatService
{
    public function isConfigured(): bool
    {
        return ! empty(config('ai-chat.gemini.api_key'));
    }

    /**
     * @return array{content: string, model: string, input_tokens: ?int, output_tokens: ?int, response_time_ms: int}
     *
     * @throws AiChatUpstreamException
     */
    public function generateReply(AiChatConversation $conversation): array
    {
        $apiKey = (string) config('ai-chat.gemini.api_key', '');
        $model = (string) config('ai-chat.gemini.model', 'gemini-2.5-flash');

        if ($apiKey === '') {
            throw new AiChatUpstreamException('GEMINI_API_KEY is not configured.', null);
        }

        $conversation->loadMissing(['enrollment.certification', 'section.chapter.part']);

        $systemPrompt = $this->buildSystemPrompt($conversation);
        $contents = $this->buildHistoryContents($conversation);

        $baseUrl = rtrim((string) config('ai-chat.gemini.base_url', 'https://googleapis.com'), '/');
        $endpoint = "{$baseUrl}/v1beta/models/{$model}:generateContent";

        $startedAt = microtime(true);

        try {
            $response = Http::timeout((int) config('ai-chat.gemini.timeout', 30))
                ->withHeaders([
                    'x-goog-api-key' => $apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->post($endpoint, [
                    'systemInstruction' => [
                        'parts' => [['text' => $systemPrompt]],
                    ],
                    'contents' => $contents,
                ]);
        } catch (Throwable $e) {
            throw new AiChatUpstreamException('Gemini API connection failed: '.$e->getMessage(), null);
        }

        $elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

        if (! $response->successful()) {
            throw new AiChatUpstreamException(
                'Gemini API returned HTTP '.$response->status(),
                $response->status(),
            );
        }

        $json = $response->json();
        $text = (string) data_get($json, 'candidates.0.content.parts.0.text', '');

        if ($text === '') {
            throw new AiChatUpstreamException('Gemini API returned empty response.', $response->status());
        }

        return [
            'content' => $text,
            'model' => $model,
            'input_tokens' => data_get($json, 'usageMetadata.promptTokenCount'),
            'output_tokens' => data_get($json, 'usageMetadata.candidatesTokenCount'),
            'response_time_ms' => max(1, $elapsedMs),
        ];
    }

    public function generateTitle(AiChatConversation $conversation, string $firstQuestion, string $firstAnswer): string
    {
        if (! (bool) config('ai-chat.auto_title', true) || ! $this->isConfigured()) {
            return Str::limit(trim($firstQuestion), 40, '…');
        }

        $apiKey = (string) config('ai-chat.gemini.api_key', '');
        $model = (string) config('ai-chat.gemini.model', 'gemini-2.5-flash');
        $baseUrl = rtrim((string) config('ai-chat.gemini.base_url', 'https://googleapis.com'), '/');
        $endpoint = "{$baseUrl}/v1beta/models/{$model}:generateContent";

        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'x-goog-api-key' => $apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->post($endpoint, [
                    'contents' => [[
                        'role' => 'user',
                        'parts' => [[
                            'text' => "次の学習相談のやり取りを表す簡潔な日本語タイトル（25文字以内、記号や鍵括弧なし）を1行だけ出力してください。\n\n質問: {$firstQuestion}\n回答: ".Str::limit($firstAnswer, 200),
                        ]],
                    ]],
                ]);

            if ($response->successful()) {
                $title = trim((string) data_get($response->json(), 'candidates.0.content.parts.0.text', ''));
                $title = preg_replace('/[\r\n]+/', ' ', $title) ?? '';
                if ($title !== '') {
                    return Str::limit($title, 100, '');
                }
            }
        } catch (Throwable) {
            // タイトル自動生成失敗時はフォールバック
        }

        return Str::limit(trim($firstQuestion), 40, '…');
    }

    private function buildSystemPrompt(AiChatConversation $conversation): string
    {
        $parts = [(string) config('ai-chat.gemini.system_prompt')];

        $certName = $conversation->enrollment?->certification?->name;
        if ($certName) {
            $parts[] = "【受講中の資格】{$certName}";
        }

        $section = $conversation->section;
        if ($section !== null) {
            $parts[] = "【現在閲覧中の教材セクション】{$section->title}";
            if (! empty($section->body)) {
                $parts[] = "【教材本文抜粋】\n".Str::limit(strip_tags((string) $section->body), 1500);
            }
        }

        return implode("\n\n", $parts);
    }

    /**
     * @return array<int, array{role: string, parts: array<int, array{text: string}>}>
     */
    private function buildHistoryContents(AiChatConversation $conversation): array
    {
        $limit = max(1, (int) config('ai-chat.history_limit', 10));

        $messages = $conversation->messages()
            ->where('status', AiChatMessageStatus::Completed->value)
            ->reorder('created_at', 'desc')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();

        return $messages->map(fn (AiChatMessage $m): array => [
            'role' => $m->role === AiChatMessageRole::Assistant ? 'model' : 'user',
            'parts' => [['text' => $m->content]],
        ])->all();
    }
}
