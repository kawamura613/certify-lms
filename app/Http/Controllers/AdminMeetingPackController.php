<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\MeetingPackStatus;
use App\Http\Requests\MeetingPack\UpsertMeetingPackRequest;
use App\Models\MeetingPack;
use App\Models\Payment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminMeetingPackController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', MeetingPack::class);

        $keyword = $request->string('keyword')->toString();
        $status = $request->string('status')->toString();

        $query = MeetingPack::query()->ordered();

        if (class_exists(Payment::class) && method_exists(MeetingPack::class, 'payments')) {
            $query->withCount('payments');
        }

        if ($keyword !== '') {
            $query->where('name', 'like', '%'.$keyword.'%');
        }

        if ($status !== '' && MeetingPackStatus::tryFrom($status) !== null) {
            $query->where('status', $status);
        }

        $plans = $query->paginate(20)->withQueryString();

        return view('meeting-pack.management.index', [
            'plans' => $plans,
            'keyword' => $keyword,
            'status' => $status,
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', MeetingPack::class);

        return view('meeting-pack.management.create');
    }

    public function store(UpsertMeetingPackRequest $request): RedirectResponse
    {
        $this->authorize('create', MeetingPack::class);

        $validated = $request->validated();

        $plan = MeetingPack::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'meeting_count' => $validated['meeting_count'],
            'price' => $validated['price'],
            'stripe_price_id' => $validated['stripe_price_id'] ?? null,
            'sort_order' => $validated['sort_order'] ?? 0,
            'status' => MeetingPackStatus::Draft,
            'created_by_user_id' => $request->user()->id,
            'updated_by_user_id' => $request->user()->id,
        ]);

        return redirect()
            ->route('admin.meeting-packs.show', $plan)
            ->with('success', '面談パックを下書きとして作成しました。');
    }

    public function show(MeetingPack $plan): View
    {
        $this->authorize('view', $plan);

        $plan->load(['createdBy', 'updatedBy']);

        if (class_exists(Payment::class) && method_exists($plan, 'payments')) {
            $plan->load(['payments' => fn ($q) => $q->with('user')->latest('paid_at')->limit(20)]);
        }

        return view('meeting-pack.management.show', [
            'plan' => $plan,
        ]);
    }

    public function edit(MeetingPack $plan): View
    {
        $this->authorize('update', $plan);

        return view('meeting-pack.management.edit', [
            'plan' => $plan,
        ]);
    }

    public function update(UpsertMeetingPackRequest $request, MeetingPack $plan): RedirectResponse
    {
        $this->authorize('update', $plan);

        $validated = $request->validated();

        $plan->update([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'meeting_count' => $validated['meeting_count'],
            'price' => $validated['price'],
            'stripe_price_id' => $validated['stripe_price_id'] ?? null,
            'sort_order' => $validated['sort_order'] ?? 0,
            'updated_by_user_id' => $request->user()->id,
        ]);

        return redirect()
            ->route('admin.meeting-packs.show', $plan)
            ->with('success', '面談パックを更新しました。');
    }

    public function destroy(MeetingPack $plan): RedirectResponse
    {
        $this->authorize('delete', $plan);

        $plan->delete();

        return redirect()
            ->route('admin.meeting-packs.index')
            ->with('success', '面談パックを削除しました。');
    }

    public function publish(Request $request, MeetingPack $plan): RedirectResponse
    {
        $this->authorize('publish', $plan);

        $plan->update([
            'status' => MeetingPackStatus::Published,
            'updated_by_user_id' => $request->user()->id,
        ]);

        return redirect()
            ->route('admin.meeting-packs.show', $plan)
            ->with('success', '面談パックを公開しました。');
    }

    public function archive(Request $request, MeetingPack $plan): RedirectResponse
    {
        $this->authorize('archive', $plan);

        $plan->update([
            'status' => MeetingPackStatus::Archived,
            'updated_by_user_id' => $request->user()->id,
        ]);

        return redirect()
            ->route('admin.meeting-packs.show', $plan)
            ->with('success', '面談パックをアーカイブしました。');
    }

    public function unarchive(Request $request, MeetingPack $plan): RedirectResponse
    {
        $this->authorize('unarchive', $plan);

        $plan->update([
            'status' => MeetingPackStatus::Draft,
            'updated_by_user_id' => $request->user()->id,
        ]);

        return redirect()
            ->route('admin.meeting-packs.show', $plan)
            ->with('success', '面談パックを下書きに戻しました。');
    }
}
