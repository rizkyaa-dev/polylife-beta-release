<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CatatanDeletion extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $casts = ['updated_at' => 'datetime'];

    public function syncRecord(): array
    {
        $deleted = $this->updated_at->toIso8601String();

        return [
            'id' => (int) $this->id,
            'sync_uuid' => $this->sync_uuid,
            'server_version' => (int) $this->server_version,
            'deleted_at' => $deleted,
            'updated_at' => $deleted,
            'purged' => true,
            'status_sampah' => true,
        ];
    }
}
