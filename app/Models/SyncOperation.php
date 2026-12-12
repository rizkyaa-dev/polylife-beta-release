<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class SyncOperation extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'operation_uuid',
        'entity_type',
        'entity_id',
        'action',
        'status',
        'response_json',
        'error_json',
    ];

    protected function casts(): array
    {
        return [
            'error_json' => 'array',
        ];
    }

    public function setResponseJsonAttribute(?array $response): void
    {
        if (($response['entity_type'] ?? null) === 'catatan' && isset($response['record'])) {
            $response['encrypted_record'] = Crypt::encryptString(json_encode($response['record'], JSON_THROW_ON_ERROR));
            unset($response['record']);
        }
        $this->attributes['response_json'] = $response === null ? null : json_encode($response, JSON_THROW_ON_ERROR);
    }

    public function getResponseJsonAttribute(?string $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $response = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        if (isset($response['encrypted_record'])) {
            $response['record'] = json_decode(Crypt::decryptString($response['encrypted_record']), true, 512, JSON_THROW_ON_ERROR);
            unset($response['encrypted_record']);
        }

        return $response;
    }
}
