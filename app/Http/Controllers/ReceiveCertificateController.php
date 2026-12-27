<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Enrollment;
use App\Notifications\CompletionApprovedNotification;
use App\UseCases\Enrollment\ReceiveCertificateAction;
use Illuminate\Http\RedirectResponse;

class ReceiveCertificateController extends Controller
{
    public function store(Enrollment $enrollment, ReceiveCertificateAction $action): RedirectResponse
    {
        $this->authorize('receiveCertificate', $enrollment);

        $action($enrollment);

        $enrollment->refresh()->loadMissing(['user', 'certification']);

        if ($enrollment->user?->canReceiveCompletionNotification()) {
            $enrollment->user->notify(new CompletionApprovedNotification($enrollment));
        }

        return redirect()
            ->route('enrollments.show', $enrollment)
            ->with('success', '修了証を発行しました。おめでとうございます！');
    }
}
