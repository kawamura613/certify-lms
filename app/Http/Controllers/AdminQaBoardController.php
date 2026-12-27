<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\CertificationStatus;
use App\Enums\QaThreadStatus;
use App\Models\Certification;
use App\Models\QaThread;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminQaBoardController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', QaThread::class);

        $filters = [
            'status' => $request->string('status')->toString(),
            'certification_id' => $request->string('certification_id')->toString(),
            'keyword' => $request->string('keyword')->toString(),
        ];

        $certifications = Certification::query()
            ->orderBy('name')
            ->get();

        $query = QaThread::query()
            ->with(['user', 'certification'])
            ->withCount('replies');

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

    public function show(QaThread $thread): View
    {
        $this->authorize('view', $thread);

        $thread->load(['user', 'certification', 'replies.user'])
            ->loadCount('replies');

        return view('qa-thread.show', [
            'thread' => $thread,
        ]);
    }

    public function destroy(QaThread $thread): RedirectResponse
    {
        $this->authorize('delete', $thread);

        $thread->delete();

        return redirect()
            ->route('admin.qa-board.index')
            ->with('success', '質問を削除しました。');
    }
}
