<?php

namespace App\Actions\Catatan;

use App\Models\Catatan;
use App\Models\CatatanDeletion;
use App\Models\CatatanSearchToken;
use App\Models\SyncOperation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DeleteCatatanAction
{
    public function __invoke(Catatan $catatan): void
    {
        $this->deleteMany([$catatan->id]);
    }

    public function deleteMany(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        return DB::transaction(function () use ($ids): int {
            $notes = Catatan::withTrashed()->whereKey($ids)->lockForUpdate()
                ->get(['id', 'user_id', 'sync_uuid', 'server_version']);
            if ($notes->isEmpty()) {
                return 0;
            }

            $deletedAt = now();
            $ids = $notes->modelKeys();
            CatatanDeletion::insert($notes->map(fn (Catatan $note) => [
                'id' => $note->id,
                'user_id' => $note->user_id,
                'sync_uuid' => $note->sync_uuid,
                'server_version' => $note->server_version + 1,
                'updated_at' => $deletedAt,
            ])->all());
            // A lost acknowledgement must not resurrect the contents after a purge.
            SyncOperation::where('entity_type', 'catatan')->whereIn('entity_id', $ids)
                ->update(['response_json' => null]);
            if (Schema::hasTable('catatan_search_tokens')) {
                CatatanSearchToken::whereIn('catatan_id', $ids)->delete();
            }

            return (int) Catatan::withTrashed()->whereKey($ids)->forceDelete();
        });
    }
}
