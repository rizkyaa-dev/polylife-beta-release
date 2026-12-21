<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->convert(true);
    }

    public function down(): void
    {
        $this->convert(false);
    }

    private function convert(bool $encrypt): void
    {
        $query = DB::table('user_profiles')->select('id');
        $query->where(function ($fields) use ($encrypt) {
            if ($encrypt) {
                $fields->whereNotNull('phone')->orWhereNotNull('date_of_birth');
            } else {
                $fields->whereNotNull('phone_encrypted')->orWhereNotNull('birth_month_day_encrypted')
                    ->orWhereNotNull('birth_year');
            }
        });

        $query->chunkById(100, function ($ids) use ($encrypt) {
            DB::transaction(function () use ($ids, $encrypt) {
                // Re-read under lock so a concurrent profile edit cannot be overwritten.
                $rows = DB::table('user_profiles')->whereIn('id', $ids->pluck('id'))
                    ->orderBy('id')->lockForUpdate()->get();
                foreach ($rows as $row) {
                    $changes = $this->convertRow($row, $encrypt);
                    if ($changes !== []) {
                        DB::table('user_profiles')->where('id', $row->id)->update($changes);
                    }
                }
            }, 3);
        });
    }

    private function convertRow(object $row, bool $encrypt): array
    {
        if (($row->phone !== null && $row->phone_encrypted !== null)
            || ($row->date_of_birth !== null && $row->birth_month_day_encrypted !== null)
            || (($row->birth_year === null) !== ($row->birth_month_day_encrypted === null))) {
            throw new RuntimeException('Conflicting profile fields. Conversion stopped.');
        }

        $changes = [];
        if ($encrypt && $row->phone !== null) {
            $changes['phone_encrypted'] = Crypt::encryptString($row->phone);
            $changes['phone'] = null;
        } elseif (! $encrypt && $row->phone_encrypted !== null) {
            $changes['phone'] = Crypt::decryptString($row->phone_encrypted);
            $changes['phone_encrypted'] = null;
        }

        if ($encrypt && $row->date_of_birth !== null) {
            $date = $row->date_of_birth;
            $this->validateDate($date);
            $changes['birth_year'] = (int) substr($date, 0, 4);
            $changes['birth_month_day_encrypted'] = Crypt::encryptString(substr($date, 5, 5));
            $changes['date_of_birth'] = null;
        } elseif (! $encrypt && $row->birth_month_day_encrypted !== null) {
            $date = sprintf('%04d-%s', $row->birth_year, Crypt::decryptString($row->birth_month_day_encrypted));
            $this->validateDate($date);
            $changes['date_of_birth'] = $date;
            $changes['birth_year'] = null;
            $changes['birth_month_day_encrypted'] = null;
        }

        return $changes;
    }

    private function validateDate(string $date): void
    {
        // SQLite may include the midnight time from the old Eloquent date cast.
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})(?: 00:00:00)?$/D', $date, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new RuntimeException('Invalid profile birth date. Conversion stopped.');
        }
    }
};
