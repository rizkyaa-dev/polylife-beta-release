<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Keuangan\KeuanganBudgetRequest;
use App\Models\KeuanganBudget;
use App\Services\Keuangan\BudgetEvaluationService;
use App\Support\Keuangan\StatisticYearRange;
use App\Support\Time\WorkspaceClock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KeuanganBudgetController extends Controller
{
    public function __construct(
        private readonly BudgetEvaluationService $budgetService,
        private readonly StatisticYearRange $statisticYearRange,
        private readonly WorkspaceClock $clock
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $userId = (int) $user->id;
        $now = $this->clock->now($user);

        $month = filter_var($request->query('bulan'), FILTER_VALIDATE_INT);
        if ($month === false || $month < 1 || $month > 12) {
            $month = (int) $now->month;
        }

        $year = $this->statisticYearRange->resolve($request->query('tahun'), $now);
        $evaluation = $this->budgetService->evaluateUser($userId, $month, $year);

        return response()->json([
            'data' => array_merge($evaluation, [
                'tahun_options' => $this->statisticYearRange->options($now),
            ]),
        ]);
    }

    public function store(KeuanganBudgetRequest $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $attributes = [
            'user_id' => $userId,
            'kategori' => trim((string) $request->input('kategori')),
            'bulan' => (int) $request->input('bulan'),
            'tahun' => (int) $request->input('tahun'),
        ];

        $existing = KeuanganBudget::query()->where($attributes)->exists();
        $budget = KeuanganBudget::updateOrCreate($attributes, [
            'nominal_limit' => (float) $request->input('nominal_limit'),
        ]);

        return response()->json([
            'message' => 'Plafon anggaran berhasil disimpan.',
            'data' => [
                'id' => (int) $budget->id,
                'kategori' => (string) $budget->kategori,
                'nominal_limit' => (float) $budget->nominal_limit,
                'bulan' => (int) $budget->bulan,
                'tahun' => (int) $budget->tahun,
            ],
        ], $existing ? 200 : 201);
    }

    public function destroy(Request $request, int $budget): JsonResponse
    {
        $record = KeuanganBudget::query()
            ->where('id', $budget)
            ->where('user_id', $request->user()->id)
            ->first();

        if (! $record) {
            throw (new ModelNotFoundException())->setModel(KeuanganBudget::class, [$budget]);
        }

        $record->delete();

        return response()->json([
            'message' => 'Plafon anggaran berhasil dihapus.',
        ]);
    }
}
