<?php

namespace App\Actions\Catatan;

use App\Models\Catatan;
use Illuminate\Support\Collection;

class BulkForceDeleteCatatanAction
{
    public function __construct(
        private readonly DeleteCatatanAction $deleteCatatanAction
    ) {}

    /**
     * @param  Collection<int, Catatan>  $catatans
     */
    public function __invoke(Collection $catatans): int
    {
        return $this->deleteCatatanAction->deleteMany($catatans->pluck('id')->filter()->all());
    }
}
