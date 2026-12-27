<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Enums\EnrollmentStatus;
use App\Enums\UserStatus;
use App\Exceptions\AiChatUpstreamException;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Models\Section;
use App\Models\User;
use App\Services\GeminiChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AiChatController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        abort_unless((bool) config('ai-chat.enabled', true), 404);
        abort_unless(request()->user()?->status === UserStatus::InProgress, 403);

        $latest = $request->user()
            ->aiChatConversations()
            ->orderByDesc('last_message_at')
            ->orderByDesc('created_at')
            ->first();

        if ($latest !== null) {
            return redirect()->route('ai-chat.conversations.show', $latest);
        }

        return view('ai-chat.empty-state');
    }

    public function storeConversation(Request $request, GeminiChatService $gemini): JsonResponse|RedirectResponse
    {
        abort_unless((bool) config('ai-chat.enabled', true), 404);
        abort_unless(request()->user()?->status === UserStatus::InProgress, 403);

        $validated = $request->validate([
            'section_id' => ['nullable', 'string', 'exists:sections,id'],
            'message' => ['nullable', 'string', 'max:2000'],
            'source' => ['nullable', 'string', 'max:32'],
        ]);

        $user = $request->user();
        $sectionId = $validated['section_id'] ?? null;

        // 教材から相談を始めた場合、同じ教材の既存会話があれば再利用して乱立を防ぐ
        if ($sectionId !== null) {
            $existing = $user->aiChatConversations()
                ->where('section_id', $sectionId)
                ->orderByDesc('last_message_at')
                ->first();

            if ($existing !== null) {
                if ($request->wantsJson()) {
                    return response()->json([
                        'conversation' => $this->serializeConversation($existing),
                    ], 200);
                }

                return redirect()->route('ai-chat.conversations.show', $existing);
            }
        }

        $section = $sectionId !== null ? Section::with('chapter.part')->find($sectionId) : null;

        $enrollmentId = null;
        if ($section?->chapter?->part?->certification_id !== null) {
            $enrollmentId = $user->enrollments()
                ->where('certification_id', $section->chapter->part->certification_id)
                ->value('id');
        }
        if ($enrollmentId === null) {
            $defaultEnrollment = $user->defaultEnrollment;
            if ($defaultEnrollment !== null && in_array($defaultEnrollment->status, [EnrollmentStatus::Learning, EnrollmentStatus::Passed], true)) {
                $enrollmentId = $defaultEnrollment->id;
            }
        }

        $initialMessage = trim((string) ($validated['message'] ?? ''));
        $defaultTitle = $section !== null
            ? Str::limit($section->title.' の相談', 100, '')
            : ($initialMessage !== '' ? Str::limit($initialMessage, 40, '…') : '新しい学習相談');

        $conversation = $user->aiChatConversations()->create([
            'enrollment_id' => $enrollmentId,
            'section_id' => $section?->id,
            'title' => $defaultTitle,
            'last_message_at' => now(),
        ]);
        if ($initialMessage !== '') {
            $this->processMessageExchange($user, $conversation, $initialMessage, $gemini);
        }
        if ($request->wantsJson()) {
            return response()->json([
                'conversation' => $this->serializeConversation($conversation->fresh()),
            ], 201);
        }

        return redirect()->route('ai-chat.conversations.show', $conversation);
    }

    public function show(Request $request, AiChatConversation $conversation): View|JsonResponse
    {
        abort_unless((bool) config('ai-chat.enabled', true), 404);
        abort_unless(request()->user()?->status === UserStatus::InProgress, 403);
        $this->authorizeOwner($request, $conversation);
        $conversation->load(['enrollment.certification', 'section', 'messages']);
        if ($request->wantsJson()) {
            return response()->json([
                'conversation' => $this->serializeConversation($conversation),
                'messages' => $conversation->messages->map(fn (AiChatMessage $m): array => $this->serializeMessage($m))->values()->all(),
            ]);
        }

        return view('ai-chat.show', [
            'conversation' => $conversation,
        ]);
    }

    public function update(Request $request, AiChatConversation $conversation): JsonResponse|RedirectResponse
    {
        abort_unless((bool) config('ai-chat.enabled', true), 404);
        abort_unless(request()->user()?->status === UserStatus::InProgress, 403);
        $this->authorizeOwner($request, $conversation);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:100'],
        ]);
        $conversation->update([
            'title' => trim($validated['title']),
        ]);
        if ($request->wantsJson()) {
            return response()->json([
                'conversation' => $this->serializeConversation($conversation->fresh()),
            ]);
        }

        return redirect()
            ->route('ai-chat.conversations.show', $conversation)
            ->with('success', '会話タイトルを更新しました。');
    }

    public function destroy(Request $request, AiChatConversation $conversation): JsonResponse|RedirectResponse
    {
        abort_unless((bool) config('ai-chat.enabled', true), 404);
        abort_unless(request()->user()?->status === UserStatus::InProgress, 403);
        $this->authorizeOwner($request, $conversation);
        $conversation->delete();
        if ($request->wantsJson()) {
            return response()->json(['deleted' => true]);
        }

        return redirect()
            ->route('ai-chat.index')
            ->with('success', '会話を削除しました。');
    }

    public function storeMessage(
        Request $request,
        AiChatConversation $conversation,
        GeminiChatService $gemini,
    ): JsonResponse {
        abort_unless((bool) config('ai-chat.enabled', true), 404);
        abort_unless(request()->user()?->status === UserStatus::InProgress, 403);
        $this->authorizeOwner($request, $conversation);
        $validated = $request->validate([
            'content' => ['required', 'string', 'min:1', 'max:2000'],
        ]);
        $user = $request->user();
        $dailyLimit = max(1, (int) config('ai-chat.daily_message_limit', 30));
        $todayCount = AiChatMessage::query()
            ->whereHas('conversation', fn ($q) => $q->where('user_id', $user->id))
            ->where('role', AiChatMessageRole::User->value)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();
        if ($todayCount >= $dailyLimit) {
            return response()->json([
                'message' => '本日の利用上限に達しました。',
            ], 429);
        }
        $result = $this->processMessageExchange($user, $conversation, trim($validated['content']), $gemini);
        if ($result['error'] !== null) {
            return response()->json([
                'user_message' => $this->serializeMessage($result['user_message']),
                'assistant_message' => $this->serializeMessage($result['assistant_message']),
                'conversation' => $this->serializeConversation($conversation->fresh()),
                'upstream_status' => $result['upstream_status'],
            ], 502);
        }

        return response()->json([
            'user_message' => $this->serializeMessage($result['user_message']),
            'assistant_message' => $this->serializeMessage($result['assistant_message']),
            'conversation' => $this->serializeConversation($conversation->fresh()),
        ], 201);
    }

    /**
     * @return array{
     *     user_message: AiChatMessage,
     *     assistant_message: AiChatMessage,
     *     error: ?string,
     *     upstream_status: ?int,
     * }
     */
    private function processMessageExchange(
        User $user,
        AiChatConversation $conversation,
        string $content,
        GeminiChatService $gemini,
    ): array {
        $isFirstTurn = $conversation->messages()->count() === 0;
        $userMessage = $conversation->messages()->create([
            'role' => AiChatMessageRole::User->value,
            'status' => AiChatMessageStatus::Completed->value,
            'content' => $content,
        ]);
        $conversation->update(['last_message_at' => now()]);
        try {
            $reply = $gemini->generateReply($conversation);
            $assistantMessage = $conversation->messages()->create([
                'role' => AiChatMessageRole::Assistant->value,
                'status' => AiChatMessageStatus::Completed->value,
                'content' => $reply['content'],
                'model' => $reply['model'],
                'input_tokens' => $reply['input_tokens'],
                'output_tokens' => $reply['output_tokens'],
                'response_time_ms' => $reply['response_time_ms'],
            ]);
            $updates = ['last_message_at' => now()];
            if ($isFirstTurn && $conversation->section_id === null && (bool) config('ai-chat.auto_title', true)) {
                $updates['title'] = $gemini->generateTitle($conversation, $content, $reply['content']);
            }
            $conversation->update($updates);

            return [
                'user_message' => $userMessage,
                'assistant_message' => $assistantMessage,
                'error' => null,
                'upstream_status' => null,
            ];
        } catch (AiChatUpstreamException $e) {
            $errorText = $e->upstreamStatus === null && ! $gemini->isConfigured()
            ? 'Gemini API キーが未設定のため、現在 AI 相談を利用できません。管理者にお問い合わせください。'
            : 'AI が応答できませんでした。しばらく時間をおいて再度お試しください。';
            $assistantMessage = $conversation->messages()->create([
                'role' => AiChatMessageRole::Assistant->value,
                'status' => AiChatMessageStatus::Error->value,
                'content' => $errorText,
                'model' => (string) config('ai-chat.gemini.model', 'gemini-2.5-flash'),
                'error_detail' => $e->getMessage(),
            ]);
            $conversation->update(['last_message_at' => now()]);

            return [
                'user_message' => $userMessage,
                'assistant_message' => $assistantMessage,
                'error' => $e->getMessage(),
                'upstream_status' => $e->upstreamStatus,
            ];
        }
    }

    private function authorizeOwner(Request $request, AiChatConversation $conversation): void
    {
        abort_unless($conversation->user_id === $request->user()->id, 403);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeConversation(AiChatConversation $conversation): array
    {
        return [
            'id' => $conversation->id,
            'title' => $conversation->title,
            'section_id' => $conversation->section_id,
            'enrollment_id' => $conversation->enrollment_id,
            'last_message_at' => $conversation->last_message_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeMessage(AiChatMessage $message): array
    {
        return [
            'id' => $message->id,
            'role' => $message->role->value,
            'status' => $message->status->value,
            'content' => $message->content,
            'created_at' => $message->created_at?->format('H:i'),
        ];
    }
}
