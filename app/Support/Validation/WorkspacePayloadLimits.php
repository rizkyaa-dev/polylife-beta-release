<?php

namespace App\Support\Validation;

use App\Rules\DecimalBoundsRule;
use App\Rules\MaxUtf8BytesRule;

final class WorkspacePayloadLimits
{
    public const MAX_DECIMAL_14_2 = '999999999999.99';

    public const MIN_KEUANGAN_NOMINAL = '0';

    public const MIN_BUDGET_LIMIT = '1000';

    public const MAX_KEUANGAN_KATEGORI_LENGTH = 100;

    public const MAX_MYSQL_TEXT_BYTES = 65535;

    /**
     * Encrypted catatans.isi expands ~1.78x via AES-256-CBC/GCM + JSON + double Base64,
     * so 36,000 raw UTF-8 bytes always fit within MySQL TEXT (65,535 bytes).
     */
    public const MAX_ENCRYPTED_CATATAN_ISI_BYTES = 36000;

    /**
     * @return list<mixed>
     */
    public static function keuanganKategoriRules(): array
    {
        return ['required', 'string', 'max:'.self::MAX_KEUANGAN_KATEGORI_LENGTH];
    }

    /**
     * @return list<mixed>
     */
    public static function keuanganNominalRules(): array
    {
        return [
            'required',
            'numeric',
            'min:0',
            new DecimalBoundsRule(
                self::MIN_KEUANGAN_NOMINAL,
                self::MAX_DECIMAL_14_2,
                maxMessage: 'Nominal maksimal Rp 999.999.999.999,99.',
            ),
        ];
    }

    /**
     * @return list<mixed>
     */
    public static function keuanganBudgetLimitRules(): array
    {
        return [
            'required',
            'numeric',
            'min:1000',
            new DecimalBoundsRule(
                self::MIN_BUDGET_LIMIT,
                self::MAX_DECIMAL_14_2,
                minMessage: 'Nominal plafon anggaran minimal Rp 1.000.',
                maxMessage: 'Nominal plafon anggaran maksimal Rp 999.999.999.999,99.',
            ),
        ];
    }

    /**
     * @return list<mixed>
     */
    public static function mysqlTextRules(bool $required = false): array
    {
        return [
            $required ? 'required' : 'nullable',
            'string',
            new MaxUtf8BytesRule(self::MAX_MYSQL_TEXT_BYTES),
        ];
    }

    /**
     * @return list<mixed>
     */
    public static function catatanIsiRules(): array
    {
        return [
            'required',
            'string',
            new MaxUtf8BytesRule(
                self::MAX_ENCRYPTED_CATATAN_ISI_BYTES,
                'Isi catatan terlalu panjang (maksimal 36.000 byte).',
            ),
        ];
    }
}
