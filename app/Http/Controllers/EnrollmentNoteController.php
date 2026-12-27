<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreEnrollmentNoteRequest;
use App\Http\Requests\UpdateEnrollmentNoteRequest;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class EnrollmentNoteController extends Controller
{
    public function store(StoreEnrollmentNoteRequest $request, Enrollment $enrollment): RedirectResponse
    {
        $this->authorize('create', [EnrollmentNote::class, $enrollment]);

        $enrollment->notes()->create([
            'author_id' => $request->user()->id,
            'body' => $request->validated('body'),
        ]);

        return redirect()
            ->route('enrollments.show', $enrollment)
            ->with('status', 'メモを追加しました。');
    }

    public function edit(EnrollmentNote $note): View
    {
        $this->authorize('update', $note);

        return view('enrollment-note.edit', [
            'note' => $note,
        ]);
    }

    public function update(UpdateEnrollmentNoteRequest $request, EnrollmentNote $note): RedirectResponse
    {
        $this->authorize('update', $note);

        $note->update([
            'body' => $request->validated('body'),
        ]);

        return redirect()
            ->route('enrollments.show', $note->enrollment_id)
            ->with('status', 'メモを更新しました。');
    }

    public function destroy(EnrollmentNote $note): RedirectResponse
    {
        $this->authorize('delete', $note);

        $enrollmentId = $note->enrollment_id;
        $note->delete();

        return redirect()
            ->route('enrollments.show', $enrollmentId)
            ->with('status', 'メモを削除しました。');
    }
}
