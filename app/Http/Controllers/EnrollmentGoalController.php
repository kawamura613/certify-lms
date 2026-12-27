<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\EnrollmentGoal\UpsertEnrollmentGoalRequest;
use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class EnrollmentGoalController extends Controller
{
    public function store(UpsertEnrollmentGoalRequest $request, Enrollment $enrollment): RedirectResponse
    {
        $this->authorize('create', [EnrollmentGoal::class, $enrollment]);

        $enrollment->goals()->create($request->validated());

        return redirect()
            ->route('enrollments.show', $enrollment)
            ->with('success', '個人目標を追加しました。');
    }

    public function edit(EnrollmentGoal $goal): View
    {
        $this->authorize('update', $goal);

        return view('enrollment-goal.edit', [
            'goal' => $goal,
        ]);
    }

    public function update(UpsertEnrollmentGoalRequest $request, EnrollmentGoal $goal): RedirectResponse
    {
        $this->authorize('update', $goal);

        $goal->update($request->validated());

        return redirect()
            ->route('enrollments.show', $goal->enrollment_id)
            ->with('success', '個人目標を更新しました。');
    }

    public function destroy(EnrollmentGoal $goal): RedirectResponse
    {
        $this->authorize('delete', $goal);

        $enrollmentId = $goal->enrollment_id;
        $goal->delete();

        return redirect()
            ->route('enrollments.show', $enrollmentId)
            ->with('success', '個人目標を削除しました。');
    }

    public function markAchieved(EnrollmentGoal $goal): RedirectResponse
    {
        $this->authorize('markAchieved', $goal);

        $goal->update(['achieved_at' => now()]);

        return redirect()
            ->route('enrollments.show', $goal->enrollment_id)
            ->with('success', '個人目標を達成済みにしました。');
    }

    public function unmarkAchieved(EnrollmentGoal $goal): RedirectResponse
    {
        $this->authorize('unmarkAchieved', $goal);

        $goal->update(['achieved_at' => null]);

        return redirect()
            ->route('enrollments.show', $goal->enrollment_id)
            ->with('success', '個人目標の達成マークを解除しました。');
    }
}
