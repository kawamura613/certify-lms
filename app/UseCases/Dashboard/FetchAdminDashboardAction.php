<?php

declare(strict_types=1);

namespace App\UseCases\Dashboard;

use App\Http\Controllers\DashboardController;
use App\Models\User;
use App\Services\EnrollmentStatsService;
use App\UseCases\Dashboard\ViewModels\AdminDashboardViewModel;
use Illuminate\Contracts\Cache\Repository;

/**
 * 管理者ダッシュボードの ViewModel を組み立てる Action。
 *
 * 全体 KPI(learning / passed / failed)/ 資格別受講中人数 上位 10 / 資格別修了率 を集約する。
 *
 * @see DashboardController::index()
 */
final class FetchAdminDashboardAction
{
    use HasDashboardSafeFetch;

    public function __construct(
        private readonly EnrollmentStatsService $stats,
    ) {}

    public function __invoke(User $admin): AdminDashboardViewModel
    {
        $ttl = (int) config('dashboard.admin_cache_ttl', 300);

        $kpi = $this->safe(fn () => app(Repository::class)->remember(
            (string) config('dashboard.admin_kpi_cache_key'),
            $ttl,
            fn () => $this->stats->adminKpi(),
        ));

        $completionRate = $this->safe(fn () => app(Repository::class)->remember(
            (string) config('dashboard.admin_completion_rate_cache_key'),
            $ttl,
            fn () => $this->stats->completionRateByCertification(),
        ));

        $byCertificationTop10 = $kpi !== null
            ? collect($kpi['by_certification'])->take(10)
            : collect();

        $isEmptyState = $kpi === null
            ? true
            : ($kpi['learning_count'] + $kpi['passed_count'] + $kpi['failed_count'] === 0);

        return new AdminDashboardViewModel(
            kpi: $kpi,
            byCertificationTop10: $byCertificationTop10,
            completionRateByCertification: $completionRate,
            isEmptyState: $isEmptyState,
        );
    }
}
