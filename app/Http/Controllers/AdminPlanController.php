<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\PlanStatus;
use App\Http\Requests\Plan\UpsertPlanRequest;
use App\Models\Plan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminPlanController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', Plan::class);

        $keyword = $request->string('keyword')->toString();
        $status = $request->string('status')->toString();

        $query = Plan::query()
            ->withCount('users')
            ->ordered();

        if ($keyword !== '') {
            $query->where('name', 'like', '%'.$keyword.'%');
        }

        if ($status !== '' && PlanStatus::tryFrom($status) !== null) {
            $query->where('status', $status);
        }

        $plans = $query->paginate(20)->withQueryString();

        return view('plan.management.index', [
            'plans' => $plans,
            'keyword' => $keyword,
            'status' => $status,
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Plan::class);

        return view('plan.management.create');
    }

    public function store(UpsertPlanRequest $request): RedirectResponse
    {
        $this->authorize('create', Plan::class);

        $validated = $request->validated();

        $plan = Plan::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'duration_days' => $validated['duration_days'],
            'default_meeting_quota' => $validated['default_meeting_quota'],
            'sort_order' => $validated['sort_order'] ?? 0,
            'status' => PlanStatus::Draft,
            'created_by_user_id' => $request->user()->id,
            'updated_by_user_id' => $request->user()->id,
        ]);

        return redirect()
            ->route('admin.plans.show', $plan)
            ->with('success', 'プランを下書きとして作成しました。');
    }

    public function show(Plan $plan): View
    {
        $this->authorize('view', $plan);

        $plan->load(['createdBy', 'updatedBy', 'users']);

        return view('plan.management.show', [
            'plan' => $plan,
        ]);
    }

    public function edit(Plan $plan): View
    {
        $this->authorize('update', $plan);

        return view('plan.management.edit', [
            'plan' => $plan,
        ]);
    }

    public function update(UpsertPlanRequest $request, Plan $plan): RedirectResponse
    {
        $this->authorize('update', $plan);

        $validated = $request->validated();

        $plan->update([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'duration_days' => $validated['duration_days'],
            'default_meeting_quota' => $validated['default_meeting_quota'],
            'sort_order' => $validated['sort_order'] ?? 0,
            'updated_by_user_id' => $request->user()->id,
        ]);

        return redirect()
            ->route('admin.plans.show', $plan)
            ->with('success', 'プランを更新しました。');
    }

    public function destroy(Plan $plan): RedirectResponse
    {
        $this->authorize('delete', $plan);

        $plan->delete();

        return redirect()
            ->route('admin.plans.index')
            ->with('success', 'プランを削除しました。');
    }

    public function publish(Request $request, Plan $plan): RedirectResponse
    {
        $this->authorize('publish', $plan);

        $plan->update([
            'status' => PlanStatus::Published,
            'updated_by_user_id' => $request->user()->id,
        ]);

        return redirect()
            ->route('admin.plans.show', $plan)
            ->with('success', 'プランを公開しました。');
    }

    public function archive(Request $request, Plan $plan): RedirectResponse
    {
        $this->authorize('archive', $plan);

        $plan->update([
            'status' => PlanStatus::Archived,
            'updated_by_user_id' => $request->user()->id,
        ]);

        return redirect()
            ->route('admin.plans.show', $plan)
            ->with('success', 'プランをアーカイブしました。');
    }

    public function unarchive(Request $request, Plan $plan): RedirectResponse
    {
        $this->authorize('unarchive', $plan);

        $plan->update([
            'status' => PlanStatus::Draft,
            'updated_by_user_id' => $request->user()->id,
        ]);

        return redirect()
            ->route('admin.plans.show', $plan)
            ->with('success', 'プランを下書きに戻しました。');
    }
}
