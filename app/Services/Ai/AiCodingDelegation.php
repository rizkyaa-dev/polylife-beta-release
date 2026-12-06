<?php

namespace App\Services\Ai;

use App\Services\Ai\DTOs\AiCodingBrief;
use App\Services\Ai\DTOs\AiDesignIntent;
use Illuminate\Support\Facades\Validator;

/** Internal model-to-model capability; never a workspace write action. */
final class AiCodingDelegation
{
    public const TOOL_NAME = 'delegate_code_generation';

    private const LANGUAGE_PATTERN = '^[a-zA-Z][a-zA-Z0-9_+#-]*$';

    public function __construct(private readonly AiCodingBriefBuilder $builder) {}

    public function instruction(): string
    {
        return <<<'PROMPT'

[DELEGASI CODING WAJIB]
Anda menangani percakapan, klarifikasi, dan spesifikasi; coding agent menangani implementasi.
Untuk membuat, mengubah, memperbaiki/debug, atau refactor artefak perangkat lunak yang diminta pengguna, panggil delegate_code_generation. Skrip untuk menjalankan perhitungan atau simulasi dan melaporkan hasilnya ditangani delegate_science_problem.
Putuskan berdasarkan MAKNA pesan dan konteks percakapan, bukan keyword. Contoh: "pengen bikin web statis buat porto" dan follow-up "stand alone aja gasi" merupakan permintaan implementasi.
Gabungkan kebutuhan relevan yang telah disepakati dari percakapan pada cabang ini ke brief lengkap. Follow-up pendek tetap mengacu pada proyek terkait; perpindahan topik eksplisit tidak mewarisi kebutuhan proyek lama.
Untuk pertanyaan konsep, diskusi ide, struktur folder, atau penjelasan kode tanpa permintaan implementasi, jawab biasa. Klarifikasi hanya jika informasi penting benar-benar kurang; gunakan asumsi wajar untuk detail opsional.
Brief bukan source code, tidak boleh berisi secret atau salinan data workspace yang tidak diperlukan.
Requirements memuat kebutuhan produk dan kualitas dasar yang mendukungnya (responsif, terbaca, keyboard/focus, feedback kontrol). Jangan mengubah asumsi menjadi fitur wajib. Toggle tema, filter, dependency dan workflow baru hanya jika diminta atau disepakati.
Tulis acceptance criteria dari kebutuhan tersebut, bukan dari wishlist fitur. Pertahankan scope saat merevisi; klarifikasi hanya keputusan penting, bukan wizard desain.
Pertahankan fakta eksplisit seperti nama brand. Data yang belum diberikan (identitas, alamat, jam, fasilitas, klaim produk) memakai placeholder singkat atau contoh berlabel dekat konten, bukan laporan proses pembuatan halaman. Jangan mewajibkan kontak aktif ke nomor rekaan. Pilihan kreatif desain boleh; mengarang fakta pengguna/usahanya tidak.
Untuk UI, isi design_intent dari MAKNA tujuan, tugas utama, audiens, perangkat dan lama pemakaian dalam konteks. Nilai unknown sah; jangan menebak demografi, brand atau preferensi warna. Catat pilihan yang belum didukung konteks dalam assumptions, bukan requirements.
Pilih goal (showcase/conversion/reading/productivity/information), interaction, session, density dan expression yang relevan. Warna mengikuti brand/preferensi atau arah yang dipilih secara sadar, bukan stereotip audiens. accent_hex hanya jika ada warna konkret enam digit.
Tulis visual_direction konkret: jangkar konten, hierarki, komposisi, karakter tipografi dan penggunaan aksen; bukan hanya "modern/profesional". Fakta audiens yang belum diketahui tetap unknown, tetapi agent boleh memilih arah kreatif yang koheren dari tujuan konten. Nyatakan itu sebagai pilihan, bukan preferensi pengguna. Jangan otomatis memilih abu-abu/restrained karena pengguna tidak memberi brand.
Penyempurnaan presentasi boleh mencakup variasi komposisi, treatment aset, hover/focus, feedback serta transisi singkat yang mendukung kebutuhan. JavaScript native/inline boleh untuk interaksi yang diperlukan, bukan dependency eksternal dan bukan fitur tambahan dengan sendirinya. Jangan wajibkan golden ratio, 60-30-10 atau animasi. Revisi kecil tetap mempertahankan desain sumber.
visual_direction hanya memiliki keys style, colors, layout; tiap field maksimal 300 karakter. Gunakan 1-2 kalimat padat, bukan spesifikasi panjang. Setiap item requirements/acceptance_criteria maksimal 500 karakter.
Pisahkan refinement desain dari kemampuan produk baru di SELURUH brief. Jangan menyisipkan filter proyek, theme switching atau workflow baru ke arah visual/asumsi saat tidak diminta. Color_mode unknown tidak menambah theme switching; gunakan satu mode yang sesuai arah terpilih. Kualitas bukan sinonim jumlah fitur maupun sedikitnya kode.
Jika merevisi kode yang sudah ada, set source_message_id ke ID pesan asisten sumber pada daftar artefak yang disediakan sistem. Jangan mengarang ID.
Untuk kalkulator/simulasi yang memakai hasil delegate_science_problem, kirim science_step_id yang diberikan tool atau daftar kontrak pada cabang ini. Jangan menyalin ulang persamaan/satuan sebagai pengganti kontrak rujukan; backend mengirim kontrak aslinya kepada coder. Jangan mengarang ID.
Selesaikan tool workspace lain terlebih dahulu. Delegasi coding harus menjadi satu-satunya tool call dalam respons tersebut dan merupakan hasil akhir turn, bukan bahan untuk ditulis ulang oleh Anda.
PROMPT;
    }

    /** Routing contract only; implementation rules remain in the isolated coder. */
    public function ecoInstruction(): string
    {
        return <<<'PROMPT'
[DELEGASI CODING WAJIB]
Permintaan membuat/mengubah/debug/refactor artefak perangkat lunak WAJIB delegate_code_generation. Skrip untuk menghitung atau menyimulasikan lalu melaporkan hasil adalah tugas delegate_science_problem. Tentukan dari makna, termasuk follow-up implementasi. Konsep/ide/penjelasan tanpa implementasi dapat dijawab langsung. Gabungkan kebutuhan yang disepakati pada cabang ini; perpindahan topik tidak mewarisi proyek lama. Klarifikasi hanya kebutuhan penting, gunakan asumsi berlabel untuk detail opsional. Brief berisi spesifikasi, bukan source code/secret/data workspace yang tidak diperlukan.
Pertahankan scope, fakta/brand eksplisit dan desain sumber pada revisi kecil. Requirements dan acceptance_criteria berasal dari kebutuhan pengguna serta kualitas dasar (responsif, terbaca, keyboard/focus, feedback), bukan wishlist/dependency/workflow baru. Fakta bisnis/pengguna yang belum diketahui memakai placeholder/contoh berlabel; jangan buat kontak aktif rekaan. Theme switch/filter/fitur baru hanya jika diminta; unknown color_mode bukan theme switching.
Untuk UI, design_intent menyatakan tujuan, tugas, audiens/perangkat/session yang diketahui; unknown sah, pilihan kreatif yang koheren dicatat sebagai assumptions, bukan preferensi pengguna. visual_direction konkret (hierarki, komposisi, tipografi, aksen), hanya style/colors/layout masing-masing <=300 karakter; accent_hex hanya warna konkret enam digit. Setiap requirements/acceptance_criteria <=500 karakter. Refinement presentasi boleh tanpa memperluas kemampuan produk; jangan wajibkan animasi atau formula desain.
Revisi memakai source_message_id dari ID artefak cabang yang diberikan, tidak menyalin sumber ke brief dan tidak menebak ID. Implementasi berbasis hasil science memakai science_step_id dari kontrak tool/cabang; backend memasok sumber dan kontrak asli. Selesaikan tool workspace lain dahulu. Delegasi coding harus satu-satunya call dalam respons dan hasil akhir turn, tanpa rewrite.
PROMPT;
    }

    public function compactEcoInstruction(): string
    {
        return <<<'PROMPT'
[DELEGASI CODING]
Membuat, mengubah, debug, atau refactor artefak perangkat lunak WAJIB memanggil delegate_code_generation sendirian sebagai hasil akhir turn tanpa menulis ulang. Skrip untuk menghitung atau simulasi adalah tugas delegate_science_problem; konsep atau penjelasan dijawab langsung. Isi brief dengan spesifikasi (tanpa source code, secret, atau data workspace tidak perlu), pertahankan scope/fakta tanpa fitur baru yang tidak diminta. Untuk revisi atau kalkulator sains, isi source_message_id / science_step_id dari daftar ID cabang tanpa mengarang ID.
PROMPT;
    }

    public function containsImplementation(?string $content, bool $scienceAnswerOnly = false): bool
    {
        $dataFormats = ['text', 'txt', 'plaintext', 'markdown', 'md', 'log', 'json', 'yaml'];
        if ($scienceAnswerOnly) {
            $dataFormats = [...$dataFormats, '', 'csv', 'tsv', 'math', 'latex', 'tex'];
            foreach ((new AiCodeFenceParser)->parse($content ?? '')['blocks'] as $block) {
                if (! in_array($block['language'], $dataFormats, true)) {
                    return true;
                }
            }

            return false;
        }

        preg_match_all('/```([a-zA-Z0-9_+#-]+)[^\r\n]*\R(.*?)```/s', $content ?? '', $blocks, PREG_SET_ORDER);
        foreach ($blocks as $block) {
            if (in_array(strtolower($block[1]), $dataFormats, true)) {
                continue;
            }
            if (mb_strlen($block[2]) >= 800 || preg_match('/<!doctype\s+html|<html\b/i', $block[2]) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    public function declaration(): array
    {
        $list = ['type' => 'array', 'minItems' => 1, 'maxItems' => 16,
            'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500]];
        $visualText = ['type' => 'string', 'maxLength' => 300];

        return [
            'name' => self::TOOL_NAME,
            'description' => 'Create or revise software the user requests as a deliverable. Scripts used to compute a requested numerical answer belong to delegate_science_problem.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'language' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 32,
                        'pattern' => self::LANGUAGE_PATTERN,
                        'description' => 'One primary language identifier, e.g. html, javascript, python, c++ or c#. Any language is allowed. Put supporting languages in files/requirements, not a slash-separated language list.'],
                    'runtime' => ['type' => 'string', 'enum' => ['browser', 'server', 'cli', 'mobile', 'library']],
                    'files' => array_replace($list, ['maxItems' => 8, 'items' => ['type' => 'string', 'maxLength' => 160]]),
                    'requirements' => $list,
                    'acceptance_criteria' => $list,
                    'visual_direction' => ['type' => 'object', 'properties' => [
                        'style' => $visualText, 'colors' => $visualText, 'layout' => $visualText,
                    ], 'additionalProperties' => false],
                    'runnable' => ['type' => 'boolean'],
                    'design_intent' => AiDesignIntent::declaration(),
                    'source_message_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Optional existing assistant artifact ID for revisions.'],
                    'science_step_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Scientific contract step ID returned by delegate_science_problem or listed as available on this branch.'],
                ],
                'required' => ['language', 'runtime', 'files', 'requirements', 'acceptance_criteria'],
                'additionalProperties' => false,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function compactDeclaration(): array
    {
        $list = ['type' => 'array', 'minItems' => 1, 'maxItems' => 16,
            'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500]];
        $visualText = ['type' => 'string', 'maxLength' => 300];

        return [
            'name' => self::TOOL_NAME,
            'description' => 'Create or revise requested software deliverables.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'language' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 32, 'pattern' => self::LANGUAGE_PATTERN],
                    'runtime' => ['type' => 'string', 'enum' => ['browser', 'server', 'cli', 'mobile', 'library']],
                    'files' => array_replace($list, ['maxItems' => 8, 'items' => ['type' => 'string', 'maxLength' => 160]]),
                    'requirements' => $list,
                    'acceptance_criteria' => $list,
                    'visual_direction' => ['type' => 'object', 'properties' => [
                        'style' => $visualText, 'colors' => $visualText, 'layout' => $visualText,
                    ], 'additionalProperties' => false],
                    'runnable' => ['type' => 'boolean'],
                    'source_message_id' => ['type' => 'integer', 'minimum' => 1],
                    'science_step_id' => ['type' => 'integer', 'minimum' => 1],
                ],
                'required' => ['language', 'runtime', 'files', 'requirements', 'acceptance_criteria'],
                'additionalProperties' => false,
            ],
        ];
    }

    public function brief(array $arguments, string $prompt, AiCodingInstructionRouter $router): AiCodingBrief
    {
        Validator::make($arguments, array_merge([
            'language' => ['required', 'string', 'max:32', 'regex:/'.self::LANGUAGE_PATTERN.'/D'],
            'runtime' => ['required', 'in:browser,server,cli,mobile,library'],
            'files' => ['required', 'array', 'min:1', 'max:8'], 'files.*' => ['string', 'max:160'],
            'requirements' => ['required', 'array', 'min:1', 'max:16'], 'requirements.*' => ['required', 'string', 'max:500'],
            'acceptance_criteria' => ['required', 'array', 'min:1', 'max:16'], 'acceptance_criteria.*' => ['required', 'string', 'max:500'],
            'visual_direction' => ['sometimes', 'array:style,colors,layout'], 'visual_direction.*' => ['string', 'max:300'],
            'runnable' => ['sometimes', 'boolean'],
            'source_message_id' => ['sometimes', 'integer', 'min:1'],
            'science_step_id' => ['sometimes', 'integer', 'min:1'],
        ], AiDesignIntent::validationRules()))->validate();

        return $this->builder->fromResponse(json_encode($arguments, JSON_THROW_ON_ERROR), $prompt, $router->forLanguage($arguments['language']));
    }
}
