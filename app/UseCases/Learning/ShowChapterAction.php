<?php

declare(strict_types=1);

namespace App\UseCases\Learning;

use App\Enums\CertificationStatus;
use App\Enums\ContentStatus;
use App\Enums\EnrollmentStatus;
use App\Models\Chapter;
use App\Models\SectionProgress;
use App\Models\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * /learning/chapters/{chapter} (4 階層目、Section 一覧) のデータを準備する Action。
 *
 * 受講登録（Learning / Passed）がない場合は 403、
 * cascade visibility (Chapter / 親 Part / 親 Certification のいずれかが非公開) で 404、
 * 公開済 Section 一覧と受講生の読了済 Section ID 配列を併せて返す (Section 行の読了バッジ用)。
 */
final class ShowChapterAction
{
    /**
     * @return array<string, mixed>
     */
    public function __invoke(Chapter $chapter, User $student): array
    {
        $chapter->loadMissing('part.certification');

        if (
            $chapter->status !== ContentStatus::Published
            || $chapter->part === null
        if ($chapter->part === null) {
            throw new NotFoundHttpException;
        }

        $enrollment = $student->enrollments()
            ->where('certification_id', $chapter->part->certification_id)
            ->whereIn('status', [EnrollmentStatus::Learning->value, EnrollmentStatus::Passed->value])
            ->first();

        if ($enrollment === null) {
            throw new AccessDeniedHttpException;
        }

        if (
            $chapter->status !== ContentStatus::Published
            || $chapter->part->status !== ContentStatus::Published
            || $chapter->part->certification?->status !== CertificationStatus::Published
        ) {
            throw new NotFoundHttpException;
        }

        $sections = $chapter->sections()
            ->where('status', ContentStatus::Published->value)
            ->ordered()
            ->get();

        $completedSectionIds = [];
        if ($sections->isNotEmpty()) {
            $completedSectionIds = SectionProgress::query()
                ->where('enrollment_id', $enrollment->id)
                ->whereIn('section_id', $sections->pluck('id'))
                ->pluck('section_id')
                ->all();
        }

        return [
            'chapter' => $chapter,
            'sections' => $sections,
            'completedSectionIds' => $completedSectionIds,
        ];
    }
}
