<?php

namespace App\Actions\Catatan;

use App\Models\Catatan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BulkRestoreCatatanAction
{
    public function __construct(
        private readonly RestoreCatatanAction $restoreCatatanAction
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

        return Catatan::query()
            ->whereKey($ids)
            ->update([
                'status_sampah' => false,
                'server_version' => DB::raw('COALESCE(server_version, 1) + 1'),
                'updated_at' => now(),
            ]);
    }
}
