<?php

namespace App\Actions\Jadwal;

use App\Models\Matkul;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ResolveMatkulListAction
{
    private const MAX_CODE_GENERATION_ATTEMPTS = 5;

    public function __invoke(int $userId, array $selectedIds, bool $createMatkul, array $matkulData): ?string
    {
        $ids = collect($selectedIds);

        $nama = trim((string) ($matkulData['matkul_nama'] ?? ''));
        if ($createMatkul && $nama !== '') {
            $matkul = $this->createInlineMatkul($userId, $nama, $matkulData);
            $ids->push($matkul->id);
        }

        $normalized = $ids
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique()
            ->values();

        if ($normalized->isEmpty()) {
            return null;
        }

        return $normalized->implode(';') . ';';
    }

    /**
     * @param  array<string, mixed>  $matkulData
     */
    private function createInlineMatkul(int $userId, string $nama, array $matkulData): Matkul
    {
        $rawSemester = $matkulData['matkul_semester'] ?? null;
        $semester = ($rawSemester !== null && $rawSemester !== '')
            ? max(1, min(14, (int) $rawSemester))
            : 1;

        $explicitKode = trim((string) ($matkulData['matkul_kode'] ?? ''));

        $baseAttributes = [
            'user_id' => $userId,
            'nama' => Str::limit($nama, 150, ''),
            'kelas' => '',
            'dosen' => '',
            'semester' => $semester,
            'sks' => 2,
            'hari' => '',
            'jam_mulai' => '',
            'jam_selesai' => '',
            'ruangan' => '',
            'warna_label' => '#2563eb',
            'catatan' => '',
        ];

        if ($explicitKode !== '') {
            if ($this->kodeExists($userId, $explicitKode)) {
                throw ValidationException::withMessages([
                    'matkul_kode' => ['Kode mata kuliah sudah digunakan.'],
                ]);
            }

            try {
                return Matkul::query()->create($baseAttributes + ['kode' => $explicitKode]);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages([
                    'matkul_kode' => ['Kode mata kuliah sudah digunakan.'],
                ]);
            }
        }

        for ($attempt = 0; $attempt < self::MAX_CODE_GENERATION_ATTEMPTS; $attempt++) {
            $candidate = $this->generateUniqueKode($userId, $nama);

            try {
                return Matkul::query()->create($baseAttributes + ['kode' => $candidate]);
            } catch (UniqueConstraintViolationException) {
                continue;
            }
        }

        throw ValidationException::withMessages([
            'matkul_kode' => ['Gagal menghasilkan kode mata kuliah unik. Silakan masukkan kode secara manual.'],
        ]);
    }

    private function generateUniqueKode(int $userId, string $nama): string
    {
        $ascii = preg_replace('/[^A-Z0-9]/', '', Str::upper(Str::ascii($nama))) ?? '';
        $prefix = substr($ascii, 0, 6);
        if ($prefix === '') {
            $prefix = 'MK';
        }

        for ($i = 0; $i < 5; $i++) {
            $suffix = Str::upper(Str::random(6));
            $candidate = substr($prefix.'-'.$suffix, 0, 20);
            if (! $this->kodeExists($userId, $candidate)) {
                return $candidate;
            }
        }

        return substr($prefix.'-'.Str::upper(Str::random(6)), 0, 20);
    }

    private function kodeExists(int $userId, string $kode): bool
    {
        return Matkul::query()
            ->where('user_id', $userId)
            ->whereRaw('LOWER(kode) = ?', [Str::lower($kode)])
            ->exists();
    }
}
