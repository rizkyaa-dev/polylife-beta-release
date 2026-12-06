<?php

namespace App\Actions\Catatan;

use App\Models\Catatan;
use App\Models\CatatanSearchToken;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BulkForceDeleteCatatanAction
{
    public function __construct(
        private readonly DeleteCatatanAction $deleteCatatanAction
    ) {
    }

    /**
     * @param  Collection<int, Catatan>  $catatans
     */
    public function __invoke(Collection $catatans): int
    {
        $ids = $catatans->pluck('id')->filter()->values()->all();
        if ($ids === []) {
            return 0;
        }

        return DB::transaction(function () use ($ids): int {
            if (Schema::hasTable('catatan_search_tokens')) {
                CatatanSearchToken::query()->whereIn('catatan_id', $ids)->delete();
            }

            return (int) Catatan::query()->withTrashed()->whereKey($ids)->forceDelete();
        });
    }
}
