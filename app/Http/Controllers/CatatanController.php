<?php

namespace App\Http\Controllers;

use App\Actions\Catatan\BulkForceDeleteCatatanAction;
use App\Actions\Catatan\BulkRestoreCatatanAction;
use App\Actions\Catatan\BulkTrashCatatanAction;
use App\Actions\Catatan\DeleteCatatanAction;
use App\Actions\Catatan\RestoreCatatanAction;
use App\Actions\Catatan\SaveCatatanAction;
use App\Actions\Catatan\TrashCatatanAction;
use App\Http\Requests\Catatan\BulkProcessTrashCatatanRequest;
use App\Http\Requests\Catatan\BulkTrashCatatanRequest;
use App\Http\Requests\Catatan\StoreCatatanRequest;
use App\Http\Requests\Catatan\UpdateCatatanRequest;
use App\Models\Catatan;
use App\Services\Ai\AiMarkdownRenderer;
use App\Services\Catatan\CatatanSearchIndexer;
use App\Support\Validation\WorkspacePayloadLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class CatatanController extends Controller
{
    private const INDEX_PER_PAGE = 12;

    private const MANAGE_PER_PAGE = 20;

    private const TRASH_PER_PAGE = 20;

    private const RAIL_PER_PAGE = 15;

    private const RAIL_MAX_PER_PAGE = 24;

    private const MAX_SEARCH_TOKENS = 12;

    private const MAX_FILTER_PAGE = 50;

    public function __construct(
        private readonly SaveCatatanAction $saveCatatanAction,
        private readonly TrashCatatanAction $trashCatatanAction,
        private readonly RestoreCatatanAction $restoreCatatanAction,
        private readonly DeleteCatatanAction $deleteCatatanAction,
        private readonly BulkTrashCatatanAction $bulkTrashCatatanAction,
        private readonly BulkRestoreCatatanAction $bulkRestoreCatatanAction,
        private readonly BulkForceDeleteCatatanAction $bulkForceDeleteCatatanAction,
        private readonly CatatanSearchIndexer $catatanSearchIndexer,
        private readonly AiMarkdownRenderer $markdownRenderer
    ) {}

    public function index()
    {
        $userId = Auth::id();

        $catatans = Catatan::query()
            ->selectWebSummary()
            ->where('user_id', $userId)
            ->where('status_sampah', false)
            ->latest('tanggal')
            ->latest('id')
            ->paginate(self::INDEX_PER_PAGE);

        $trashCount = $this->trashCount($userId);

        return view('catatan.index', compact('catatans', 'trashCount'));
    }

    public function manage(Request $request)
    {
        $userId = Auth::id();
        $search = trim((string) $request->string('q'));
        $dateFrom = trim((string) $request->string('date_from'));
        $dateTo = trim((string) $request->string('date_to'));
        $sort = (string) $request->string('sort', 'latest');

        $query = Catatan::query()
            ->selectWebSummary()
            ->where('user_id', $userId)
            ->where('status_sampah', false);

        $this->applySearchFilter($query, $search);
        $this->applyDateFilters($query, $dateFrom, $dateTo);

        match ($sort) {
            'oldest' => $query->oldest('tanggal')->oldest('id'),
            'title_asc' => $query->orderBy('judul')->latest('tanggal'),
            'title_desc' => $query->orderByDesc('judul')->latest('tanggal'),
            default => $query->latest('tanggal')->latest('id'),
        };

        $catatans = $query
            ->paginate(self::MANAGE_PER_PAGE)
            ->withQueryString();
        $trashCount = $this->trashCount($userId);

        return view('catatan.manage', [
            'catatans' => $catatans,
            'trashCount' => $trashCount,
            'filters' => [
                'q' => $search,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'sort' => $sort,
            ],
        ]);
    }

    public function trash()
    {
        $catatans = Catatan::query()
            ->selectWebSummary()
            ->where('user_id', Auth::id())
            ->where('status_sampah', true)
            ->latest('updated_at')
            ->latest('id')
            ->paginate(self::TRASH_PER_PAGE);

        return view('catatan.sampah', compact('catatans'));
    }

    public function create()
    {
        return view('catatan.create');
    }

    public function store(StoreCatatanRequest $request)
    {
        $userId = (int) Auth::id();
        $catatan = ($this->saveCatatanAction)(null, $userId, $request->validated());

        if ($request->wantsJson()) {
            return response()->json([
                'data' => $this->serializeCatatan($catatan, true),
                'message' => 'Catatan berhasil ditambahkan.',
                'trash_count' => $this->trashCount($userId),
            ], 201);
        }

        return redirect()->route('catatan.index')->with('success', 'Catatan berhasil ditambahkan.');
    }

    public function preview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'isi' => ['nullable', ...array_values(array_filter(
                WorkspacePayloadLimits::catatanIsiRules(),
                fn ($rule) => $rule !== 'required'
            ))],
        ]);

        $isi = (string) ($validated['isi'] ?? '');

        return response()->json([
            'html' => $this->markdownRenderer->renderDocument($isi),
        ]);
    }

    public function show(Request $request, Catatan $catatan): JsonResponse
    {
        $this->authorizeAccess($catatan);

        return response()->json([
            'data' => [
                'id' => (int) $catatan->id,
                'judul' => (string) $catatan->judul,
                'isi' => (string) ($catatan->isi ?? ''),
                'rendered_html' => $this->markdownRenderer->renderDocument($catatan->isi),
                'preview_isi' => $catatan->previewForDisplay(),
                'show_preview' => (bool) $catatan->show_preview,
                'tanggal' => optional($catatan->tanggal)->toDateString() ?? (string) $catatan->tanggal,
                'status_sampah' => (bool) $catatan->status_sampah,
                'created_at' => optional($catatan->created_at)->toIso8601String(),
                'updated_at' => optional($catatan->updated_at)->toIso8601String(),
            ],
        ]);
    }

    public function edit(Catatan $catatan)
    {
        $this->authorizeAccess($catatan);

        return view('catatan.edit', compact('catatan'));
    }

    public function update(UpdateCatatanRequest $request, Catatan $catatan)
    {
        $this->authorizeAccess($catatan);
        $userId = (int) Auth::id();
        $updated = ($this->saveCatatanAction)($catatan, $userId, $request->validated());

        if ($request->wantsJson()) {
            return response()->json([
                'data' => $this->serializeCatatan($updated, true),
                'message' => 'Catatan berhasil diperbarui.',
                'trash_count' => $this->trashCount($userId),
            ]);
        }

        return redirect()->route('catatan.index')->with('success', 'Catatan berhasil diperbarui.');
    }

    public function destroy(Request $request, Catatan $catatan)
    {
        $this->authorizeAccess($catatan);
        ($this->trashCatatanAction)($catatan);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Catatan dipindahkan ke sampah.',
                'trash_count' => $this->trashCount((int) Auth::id()),
            ]);
        }

        return redirect()->route('catatan.index')->with('success', 'Catatan dipindahkan ke sampah.');
    }

    public function bulkTrash(BulkTrashCatatanRequest $request)
    {
        $validated = $request->validated();
        $userId = (int) Auth::id();

        $catatans = Catatan::query()
            ->where('user_id', $userId)
            ->where('status_sampah', false)
            ->whereIn('id', $validated['catatan_ids'])
            ->get();

        $affected = ($this->bulkTrashCatatanAction)($catatans);

        if ($request->wantsJson()) {
            return response()->json([
                'affected' => $affected,
                'message' => $affected === 0
                    ? 'Tidak ada catatan yang bisa dipindahkan ke sampah.'
                    : $affected.' catatan dipindahkan ke sampah.',
                'trash_count' => $this->trashCount($userId),
            ], $affected === 0 ? 422 : 200);
        }

        $routeParams = $request->only(['q', 'date_from', 'date_to', 'sort']);
        if ($request->filled('page')) {
            $routeParams['page'] = $request->input('page');
        }

        if ($affected === 0) {
            return redirect()
                ->route('catatan.manage', $routeParams)
                ->with('error', 'Tidak ada catatan yang bisa dipindahkan ke sampah.');
        }

        return redirect()
            ->route('catatan.manage', $routeParams)
            ->with('success', $affected.' catatan dipindahkan ke sampah.');
    }

    public function restore(Request $request, Catatan $catatan)
    {
        $this->authorizeAccess($catatan);
        ($this->restoreCatatanAction)($catatan);

        if ($request->wantsJson()) {
            return response()->json([
                'data' => $this->serializeCatatan($catatan->fresh(), false),
                'message' => 'Catatan berhasil dipulihkan.',
                'trash_count' => $this->trashCount((int) Auth::id()),
            ]);
        }

        return redirect()->route('catatan.sampah')->with('success', 'Catatan berhasil dipulihkan.');
    }

    public function bulkRestore(BulkProcessTrashCatatanRequest $request)
    {
        $validated = $request->validated();
        $userId = (int) Auth::id();

        $catatans = Catatan::query()
            ->where('user_id', $userId)
            ->where('status_sampah', true)
            ->whereIn('id', $validated['catatan_ids'])
            ->get();

        $affected = ($this->bulkRestoreCatatanAction)($catatans);

        if ($request->wantsJson()) {
            return response()->json([
                'affected' => $affected,
                'message' => $affected === 0
                    ? 'Tidak ada catatan yang bisa dipulihkan.'
                    : $affected.' catatan berhasil dipulihkan.',
                'trash_count' => $this->trashCount($userId),
            ], $affected === 0 ? 422 : 200);
        }

        $routeParams = [];
        if ($request->filled('page')) {
            $routeParams['page'] = $request->integer('page');
        }

        if ($affected === 0) {
            return redirect()
                ->route('catatan.sampah', $routeParams)
                ->with('error', 'Tidak ada catatan yang bisa dipulihkan.');
        }

        return redirect()
            ->route('catatan.sampah', $routeParams)
            ->with('success', $affected.' catatan berhasil dipulihkan.');
    }

    public function forceDelete(Request $request, Catatan $catatan)
    {
        $this->authorizeAccess($catatan);
        ($this->deleteCatatanAction)($catatan);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Catatan dihapus permanen.',
                'trash_count' => $this->trashCount((int) Auth::id()),
            ]);
        }

        return redirect()->route('catatan.sampah')->with('success', 'Catatan dihapus permanen.');
    }

    public function bulkForceDelete(BulkProcessTrashCatatanRequest $request)
    {
        $validated = $request->validated();
        $userId = (int) Auth::id();

        $catatans = Catatan::query()
            ->where('user_id', $userId)
            ->where('status_sampah', true)
            ->whereIn('id', $validated['catatan_ids'])
            ->get();

        $affected = ($this->bulkForceDeleteCatatanAction)($catatans);

        if ($request->wantsJson()) {
            return response()->json([
                'affected' => $affected,
                'message' => $affected === 0
                    ? 'Tidak ada catatan yang bisa dihapus permanen.'
                    : $affected.' catatan dihapus permanen.',
                'trash_count' => $this->trashCount($userId),
            ], $affected === 0 ? 422 : 200);
        }

        $routeParams = [];
        if ($request->filled('page')) {
            $routeParams['page'] = $request->integer('page');
        }

        if ($affected === 0) {
            return redirect()
                ->route('catatan.sampah', $routeParams)
                ->with('error', 'Tidak ada catatan yang bisa dihapus permanen.');
        }

        return redirect()
            ->route('catatan.sampah', $routeParams)
            ->with('success', $affected.' catatan dihapus permanen.');
    }

    public function rail(Request $request): JsonResponse
    {
        $userId = Auth::id();
        $search = Str::limit(trim((string) $request->string('q')), 120, '');
        $scope = $request->string('scope', 'active')->toString() === 'trash' ? 'trash' : 'active';
        $sort = $request->string('sort', 'latest')->toString();
        if (! in_array($sort, ['latest', 'oldest', 'title_asc', 'title_desc'], true)) {
            $sort = 'latest';
        }
        $dateFrom = trim((string) $request->string('date_from'));
        $dateTo = trim((string) $request->string('date_to'));
        $withPreview = $request->boolean('with_preview');
        $perPage = (int) $request->integer('per_page', self::RAIL_PER_PAGE);
        $perPage = max(1, min(self::RAIL_MAX_PER_PAGE, $perPage));

        $useKeyset = $scope === 'active' && $sort === 'latest';

        $columns = $withPreview
            ? ['id', 'user_id', 'judul', 'tanggal', 'isi', 'show_preview', 'status_sampah', 'updated_at']
            : ['id', 'user_id', 'judul', 'tanggal'];

        $query = Catatan::query()
            ->select($columns)
            ->where('user_id', $userId)
            ->where('status_sampah', $scope === 'trash');

        $this->applySearchFilter($query, $search);
        $this->applyDateFilters($query, $dateFrom, $dateTo);

        $page = 1;
        if ($useKeyset) {
            $cursorTanggal = trim((string) $request->string('cursor_tanggal'));
            $cursorIdRaw = $request->input('cursor_id');
            $cursorId = is_numeric($cursorIdRaw) ? (int) $cursorIdRaw : null;

            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $cursorTanggal) || $cursorId === null || $cursorId < 1) {
                $cursorTanggal = null;
                $cursorId = null;
            }

            if ($cursorTanggal !== null && $cursorId !== null) {
                $query->where(function ($cursorQuery) use ($cursorTanggal, $cursorId): void {
                    $cursorQuery->where('tanggal', '<', $cursorTanggal)
                        ->orWhere(function ($tieQuery) use ($cursorTanggal, $cursorId): void {
                            $tieQuery->where('tanggal', $cursorTanggal)
                                ->where('id', '<', $cursorId);
                        });
                });
            }

            $rows = $query
                ->latest('tanggal')
                ->latest('id')
                ->limit($perPage + 1)
                ->get();
        } else {
            $page = max(1, min(self::MAX_FILTER_PAGE, (int) $request->integer('page', 1)));

            if ($scope === 'trash' && $sort === 'latest') {
                $query->latest('updated_at')->latest('id');
            } else {
                match ($sort) {
                    'oldest' => $query->oldest('tanggal')->oldest('id'),
                    'title_asc' => $query->orderBy('judul')->latest('tanggal')->latest('id'),
                    'title_desc' => $query->orderByDesc('judul')->latest('tanggal')->latest('id'),
                    default => $query->latest('tanggal')->latest('id'),
                };
            }

            $rows = $query
                ->offset(($page - 1) * $perPage)
                ->limit($perPage + 1)
                ->get();
        }

        $hasMore = $rows->count() > $perPage;
        $pageRows = $hasMore ? $rows->slice(0, $perPage)->values() : $rows->values();
        $last = $hasMore ? $pageRows->last() : null;

        $items = $pageRows->map(function (Catatan $catatan) use ($withPreview, $scope): array {
            $tanggal = optional($catatan->tanggal)->toDateString() ?? (string) $catatan->tanggal;

            $item = [
                'id' => (int) $catatan->id,
                'judul' => (string) $catatan->judul,
                'tanggal' => $tanggal,
                'tanggal_label' => Carbon::parse($catatan->tanggal)->translatedFormat('d M Y'),
                'show_url' => route('catatan.show', $catatan),
                'edit_url' => route('catatan.edit', $catatan),
                'destroy_url' => route('catatan.destroy', $catatan),
            ];

            if ($withPreview) {
                $item['preview_isi'] = $catatan->previewForDisplay();
                $item['show_preview'] = (bool) $catatan->show_preview;
                $item['status_sampah'] = $scope === 'trash';
                $item['restore_url'] = route('catatan.restore', $catatan);
                $item['force_delete_url'] = route('catatan.force-delete', $catatan);
                $item['updated_label'] = $catatan->updated_at?->diffForHumans() ?? '-';
            }

            return $item;
        })->values();

        $meta = [
            'per_page' => $perPage,
            'has_more' => $hasMore,
            'next_cursor' => ($useKeyset && $last) ? [
                'tanggal' => optional($last->tanggal)->toDateString() ?? (string) $last->tanggal,
                'id' => (int) $last->id,
            ] : null,
        ];

        if (! $useKeyset) {
            $meta['page'] = $page;
            $meta['next_page'] = $hasMore && $page < self::MAX_FILTER_PAGE ? $page + 1 : null;
        }

        return response()->json([
            'data' => $items,
            'meta' => $meta,
        ]);
    }

    private function applyDateFilters($query, string $dateFrom, string $dateTo): void
    {
        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $query->where('tanggal', '>=', Carbon::parse($dateFrom)->toDateString());
        }

        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $query->where('tanggal', '<', Carbon::parse($dateTo)->addDay()->toDateString());
        }
    }

    private function trashCount(int $userId): int
    {
        return Catatan::query()
            ->where('user_id', $userId)
            ->where('status_sampah', true)
            ->count();
    }

    private function serializeCatatan(Catatan $catatan, bool $includeBody = false): array
    {
        $tanggal = optional($catatan->tanggal)->toDateString() ?? (string) $catatan->tanggal;

        $payload = [
            'id' => (int) $catatan->id,
            'judul' => (string) $catatan->judul,
            'tanggal' => $tanggal,
            'tanggal_label' => Carbon::parse($catatan->tanggal)->translatedFormat('d M Y'),
            'preview_isi' => $catatan->previewForDisplay(),
            'show_preview' => (bool) $catatan->show_preview,
            'status_sampah' => (bool) $catatan->status_sampah,
            'show_url' => route('catatan.show', $catatan),
            'edit_url' => route('catatan.edit', $catatan),
            'update_url' => route('catatan.update', $catatan),
            'destroy_url' => route('catatan.destroy', $catatan),
            'restore_url' => route('catatan.restore', $catatan),
            'force_delete_url' => route('catatan.force-delete', $catatan),
        ];

        if ($includeBody) {
            $body = (string) ($catatan->isi ?? '');
            $payload['isi'] = $body;
            $payload['rendered_html'] = $this->markdownRenderer->renderDocument($body);
        }

        return $payload;
    }

    private function applySearchFilter($query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $tokenHashes = array_slice(
            $this->catatanSearchIndexer->hashesForSearch($search),
            0,
            self::MAX_SEARCH_TOKENS
        );

        $query->where(function ($builder) use ($search, $tokenHashes) {
            $builder->where('judul', 'like', '%'.$search.'%');

            if ($tokenHashes !== []) {
                $builder->orWhere(function ($tokenQuery) use ($tokenHashes) {
                    foreach ($tokenHashes as $tokenHash) {
                        $tokenQuery->whereExists(function ($exists) use ($tokenHash) {
                            $exists->selectRaw('1')
                                ->from('catatan_search_tokens')
                                ->whereColumn('catatan_search_tokens.catatan_id', 'catatans.id')
                                ->whereColumn('catatan_search_tokens.user_id', 'catatans.user_id')
                                ->where('catatan_search_tokens.token_hash', $tokenHash);
                        });
                    }
                });
            }
        });
    }

    private function authorizeAccess(Catatan $catatan): void
    {
        if ((int) $catatan->user_id !== (int) Auth::id()) {
            abort(403, 'Akses ditolak');
        }
    }
}
