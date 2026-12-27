<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AnnouncementTargetType;
use App\Enums\EnrollmentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Requests\Announcement\StoreAnnouncementRequest;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\User;
use App\Notifications\AdminAnnouncementNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdminAnnouncementController extends Controller
{
    public function index(): View
    {
        $announcements = Announcement::query()
            ->with(['targetCertification', 'targetUser', 'createdBy'])
            ->orderByDesc('dispatched_at')
            ->orderByDesc('created_at')
            ->paginate(20);

        return view('announcement.management.index', [
            'announcements' => $announcements,
        ]);
    }

    public function create(): View
    {
        $certifications = Certification::query()
            ->orderBy('name')
            ->get();

        $students = User::query()
            ->where('role', UserRole::Student)
            ->where('status', UserStatus::InProgress)
            ->orderBy('name')
            ->get();

        return view('announcement.management.create', [
            'certifications' => $certifications,
            'students' => $students,
        ]);
    }

    public function store(StoreAnnouncementRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $targetType = AnnouncementTargetType::from($validated['target_type']);

        $announcement = DB::transaction(function () use ($request, $validated, $targetType): Announcement {
            $recipients = $this->resolveRecipients(
                $targetType,
                $validated['target_certification_id'] ?? null,
                $validated['target_user_id'] ?? null,
            );

            $announcement = Announcement::create([
                'title' => $validated['title'],
                'body' => $validated['body'],
                'target_type' => $targetType,
                'target_certification_id' => $targetType === AnnouncementTargetType::Certification
                    ? ($validated['target_certification_id'] ?? null)
                    : null,
                'target_user_id' => $targetType === AnnouncementTargetType::User
                    ? ($validated['target_user_id'] ?? null)
                    : null,
                'dispatched_count' => $recipients->count(),
                'dispatched_at' => now(),
                'created_by_user_id' => $request->user()->id,
            ]);

            foreach ($recipients as $recipient) {
                $recipient->notify(new AdminAnnouncementNotification($announcement));
            }

            return $announcement;
        });

        return redirect()
            ->route('admin.announcements.show', $announcement)
            ->with('success', "お知らせを {$announcement->dispatched_count} 件配信しました。");
    }

    public function show(Announcement $announcement): View
    {
        $announcement->load(['targetCertification', 'targetUser', 'createdBy']);

        return view('announcement.management.show', [
            'announcement' => $announcement,
        ]);
    }

    /**
     * @return Collection<int, User>
     */
    private function resolveRecipients(
        AnnouncementTargetType $targetType,
        ?string $certificationId,
        ?string $userId,
    ): Collection {
        $baseQuery = User::query()
            ->where('role', UserRole::Student)
            ->where('status', UserStatus::InProgress);

        return match ($targetType) {
            AnnouncementTargetType::AllStudents => $baseQuery->get(),
            AnnouncementTargetType::Certification => $baseQuery
                ->whereHas('enrollments', function ($q) use ($certificationId) {
                    $q->where('certification_id', $certificationId)
                        ->whereIn('status', [EnrollmentStatus::Learning->value, EnrollmentStatus::Passed->value]);
                })
                ->get(),
            AnnouncementTargetType::User => $baseQuery
                ->whereKey($userId)
                ->get(),
        };
    }
}
