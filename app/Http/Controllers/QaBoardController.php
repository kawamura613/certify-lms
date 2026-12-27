<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\CertificationStatus;
use App\Enums\QaThreadStatus;
use App\Enums\UserRole;
use App\Http\Requests\QaBoard\StoreThreadRequest;
use App\Http\Requests\QaBoard\UpdateThreadRequest;
use App\Models\Certification;
use App\Models\QaThread;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class QaBoardController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', QaThread::class);

        $viewer = $request->user();
        $isAdmin = $viewer->role === UserRole::Admin;
        $filters = [
            'status' => $request->string('status')->toString(),
            'certification_id' => $request->string('certification_id')->toString(),
            'keyword' => $request->string('keyword')->toString(),
        ];

        $certificationsQuery = Certification::query()->orderBy('name');
        if (! $isAdmin) {
            $certificationsQuery->where('status', CertificationStatus::Published);
        }

        if ($viewer->role === UserRole::Coach) {
            $certificationsQuery->whereIn('id', $viewer->coachingCertificationIds());
        }

        $certifications = $certificationsQuery->get();

        $query = QaThread::query()
            ->with(['user', 'certification'])
            ->withCount('replies');

        if (! $isAdmin) {
            $query->whereHas('certification', fn ($q) => $q->where('status', CertificationStatus::Published));
        }

        if ($viewer->role === UserRole::Coach) {
            $query->whereIn('certification_id', $viewer->coachingCertificationIds());
        }

        if ($filters['status'] === QaThreadStatus::Open->value || $filters['status'] === 'unresolved') {
            $query->where('status', QaThreadStatus::Open);
        } elseif ($filters['status'] === QaThreadStatus::Resolved->value) {
            $query->where('status', QaThreadStatus::Resolved);
        }

        if ($filters['certification_id'] !== '') {
            $query->where('certification_id', $filters['certification_id']);
        }

        if ($filters['keyword'] !== '') {
            $keyword = $filters['keyword'];
            $query->where(function ($q) use ($keyword) {
                $q->where('title', 'like', '%'.$keyword.'%')
                    ->orWhere('body', 'like', '%'.$keyword.'%')
                    ->orWhereHas('replies', fn ($rq) => $rq->where('body', 'like', '%'.$keyword.'%'));
            });
        }

        $threads = $query->latest()->paginate(20)->withQueryString();

        return view('qa-thread.index', [
            'threads' => $threads,
            'filters' => $filters,
            'certifications' => $certifications,
            'publishedStatus' => CertificationStatus::Published,
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', QaThread::class);

        $certifications = Certification::query()
            ->where('status', CertificationStatus::Published)
            ->orderBy('name')
            ->get();

        return view('qa-thread.create', [
            'certifications' => $certifications,
        ]);
    }

    public function store(StoreThreadRequest $request): RedirectResponse
    {
        $this->authorize('create', QaThread::class);

        $thread = QaThread::create([
            ...$request->validated(),
            'user_id' => $request->user()->id,
            'status' => QaThreadStatus::Open,
        ]);

        return redirect()
            ->route('qa-board.show', $thread)
            ->with('success', '質問を投稿しました。');
    }

    public function show(Request $request, QaThread $thread): View
    {
        $thread->loadMissing('certification');
        if ($request->user()->role !== UserRole::Admin) {
            abort_unless($thread->certification?->status === CertificationStatus::Published, 404);
        }

        $this->authorize('view', $thread);

        $thread->load(['user', 'certification', 'replies.user'])
            ->loadCount('replies');

        return view('qa-thread.show', [
            'thread' => $thread,
        ]);
    }

    public function edit(QaThread $thread): View
    {
        $thread->loadMissing('certification');
        abort_unless($thread->certification?->status === CertificationStatus::Published, 404);

        $this->authorize('update', $thread);

        return view('qa-thread.edit', [
            'thread' => $thread,
        ]);
    }

    public function update(UpdateThreadRequest $request, QaThread $thread): RedirectResponse
    {
        $thread->loadMissing('certification');
        abort_unless($thread->certification?->status === CertificationStatus::Published, 404);

        $this->authorize('update', $thread);

        $thread->update($request->validated());

        return redirect()
            ->route('qa-board.show', $thread)
            ->with('success', '質問を更新しました。');
    }

    public function destroy(Request $request, QaThread $thread): RedirectResponse
    {
        $viewer = $request->user();
        $isAdmin = $viewer->role === UserRole::Admin;

        $thread->loadMissing('certification');
        if (! $isAdmin) {
            abort_unless($thread->certification?->status === CertificationStatus::Published, 404);
        }

        if ($viewer->role === UserRole::Student && $thread->user_id === $viewer->id && $thread->replies()->exists()) {
            return redirect()
                ->route('qa-board.show', $thread)
                ->with('error', '回答が付いているスレッドは削除できません。');
        }

        $this->authorize('delete', $thread);

        $thread->delete();

        return redirect()
            ->route($isAdmin ? 'admin.qa-board.index' : 'qa-board.index')
            ->with('success', '質問を削除しました。');
    }

    public function resolve(QaThread $thread): RedirectResponse
    {
        $thread->loadMissing('certification');
        abort_unless($thread->certification?->status === CertificationStatus::Published, 404);

        $this->authorize('resolve', $thread);

        $thread->update([
            'status' => QaThreadStatus::Resolved,
            'resolved_at' => now(),
        ]);

        return redirect()
            ->route('qa-board.show', $thread)
            ->with('success', '質問を解決済にしました。');
    }

    public function unresolve(QaThread $thread): RedirectResponse
    {
        $thread->loadMissing('certification');
        abort_unless($thread->certification?->status === CertificationStatus::Published, 404);

        $this->authorize('unresolve', $thread);

        $thread->update([
            'status' => QaThreadStatus::Open,
            'resolved_at' => null,
        ]);

        return redirect()
            ->route('qa-board.show', $thread)
            ->with('success', '質問を未解決に戻しました。');
    }
}
