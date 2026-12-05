<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Keuangan;
use App\Services\Keuangan\YearlyStatisticsService;
use App\Support\Keuangan\StatisticYearRange;
use App\Support\Time\WorkspaceClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KeuanganStatistikController extends Controller
{
    public function __construct(
        private readonly YearlyStatisticsService $yearlyStatisticsService,
        private readonly StatisticYearRange $statisticYearRange,
        private readonly WorkspaceClock $clock
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $userId = (int) $user->id;
        $now = $this->clock->now($user);

        $availableYears = Keuangan::query()
            ->where('user_id', $userId)
            ->selectRaw('DISTINCT SUBSTR(tanggal, 1, 4) as year')
            ->orderByDesc('year')
            ->pluck('year')
            ->map(fn ($y) => (int) $y)
            ->filter(fn ($y) => $y > 0)
            ->values()
            ->all();

        if ($availableYears === []) {
            $availableYears = [(int) $now->year];
        }

        $year = $this->statisticYearRange->resolveFromAvailable($request->query('tahun'), $availableYears, $now);

        $startDate = sprintf('%04d-01-01', $year);
        $endDate = sprintf('%04d-12-31', $year);

        $initialBalance = (float) Keuangan::query()
            ->where('user_id', $userId)
            ->where('tanggal', '<', $startDate)
            ->selectRaw("COALESCE(SUM(CASE WHEN jenis = 'pemasukan' THEN nominal ELSE -nominal END), 0) as balance")
            ->value('balance');

        $records = Keuangan::query()
            ->where('user_id', $userId)
            ->whereBetween('tanggal', [$startDate, $endDate])
            ->orderBy('tanggal')
            ->get(['jenis', 'kategori', 'nominal', 'tanggal']);

        $statistics = $this->yearlyStatisticsService->build($records, $year, $initialBalance);

        foreach (['topKategoriPengeluaran', 'topKategoriPemasukan'] as $mapKey) {
            if (($statistics[$mapKey] ?? []) === []) {
                $statistics[$mapKey] = (object) [];
            }
        }

        return response()->json([
            'data' => array_merge([
                'tahun' => $year,
                'tahun_options' => $availableYears,
            ], $statistics),
        ]);
    }
}
