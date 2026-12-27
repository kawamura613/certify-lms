<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\CertificationStatus;
use App\Http\Requests\QaBoard\UpsertReplyRequest;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Notifications\QaReplyReceivedNotification;
use App\Notifications\QaReplyPostedNotification;
use App\Services\NotificationDispatcher;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class QaReplyController extends Controller
{
    public function store(UpsertReplyRequest $request, QaThread $thread): RedirectResponse
    {
    public function store(
        UpsertReplyRequest $request,
        QaThread $thread,
        NotificationDispatcher $dispatcher,
    ): RedirectResponse {
        $thread->loadMissing(['certification', 'user']);
        abort_unless($thread->certification?->status === CertificationStatus::Published, 404);

        $this->authorize('create', [QaReply::class, $thread]);

        $reply = $thread->replies()->create([
            ...$request->validated(),
            'user_id' => $request->user()->id,
        ]);

        if ($thread->user_id !== $request->user()->id
            && $thread->user?->canReceiveStandardNotification()) {
            $thread->user->notify(new QaReplyReceivedNotification($reply));
        if ($thread->user !== null) {
            $dispatcher->send(
                [$thread->user],
                new QaReplyPostedNotification($thread, $reply->loadMissing('user')),
                $request->user(),
            );
        }

        return redirect()
            ->route('qa-board.show', $thread)
            ->with('success', '回答を投稿しました。');
    }

    public function edit(QaThread $thread, QaReply $reply): View
    {
        $thread->loadMissing('certification');
        abort_unless($thread->certification?->status === CertificationStatus::Published, 404);
        abort_unless($reply->qa_thread_id === $thread->id, 404);

        $this->authorize('update', $reply);

        return view('qa-thread.reply-edit', [
            'thread' => $thread,
            'reply' => $reply,
        ]);
    }

    public function update(UpsertReplyRequest $request, QaThread $thread, QaReply $reply): RedirectResponse
    {
        $thread->loadMissing('certification');
        abort_unless($thread->certification?->status === CertificationStatus::Published, 404);
        abort_unless($reply->qa_thread_id === $thread->id, 404);

        $this->authorize('update', $reply);

        $reply->update($request->validated());

        return redirect()
            ->route('qa-board.show', $thread)
            ->with('success', '回答を更新しました。');
    }

    public function destroy(QaThread $thread, QaReply $reply): RedirectResponse
    {
        $thread->loadMissing('certification');
        abort_unless($thread->certification?->status === CertificationStatus::Published, 404);
        abort_unless($reply->qa_thread_id === $thread->id, 404);

        $this->authorize('delete', $reply);

        $reply->delete();

        return redirect()
            ->route('qa-board.show', $thread)
            ->with('success', '回答を削除しました。');
    }
}
