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
Putuskan berdasarkan MAKNA pesan dan konteks percakapan, bukan keyword (misalnya "pengen bikin web statis buat porto" dan follow-up "stand alone aja gasi" adalah permintaan implementasi). Gabungkan kebutuhan yang disepakati pada cabang ini ke brief lengkap; perpindahan topik eksplisit tidak mewarisi proyek lama.
Untuk pertanyaan konsep, diskusi ide, struktur folder, atau penjelasan kode tanpa implementasi, jawab biasa. Klarifikasi hanya jika informasi penting benar-benar kurang; gunakan asumsi wajar untuk detail opsional.
Brief adalah spesifikasi, bukan source code, secret, atau salinan data workspace yang tidak diperlukan.
Requirements dan acceptance_criteria memuat kebutuhan produk serta kualitas dasar (responsif, terbaca, keyboard/focus, feedback kontrol) — bukan wishlist fitur. Untuk prompt singkat atau terbuka, jaga brief tetap ringkas (fokus pada hasil inti dan interaksi utama, cukup 3-5 item padat per daftar); jangan mengarang fitur ekstra seperti toggle auto-rotate, pintasan keyboard tambahan, counter/telemetri HUD, atau optimasi engine tingkat lanjut kecuali diminta. Pertahankan scope dan desain sumber pada revisi kecil. Toggle tema, filter, dependency eksternal, atau workflow baru hanya jika diminta/disepakati; color_mode unknown tidak menambah theme switching.
Pertahankan fakta eksplisit seperti nama brand. Data bisnis/pengguna yang belum diberikan (alamat, jam, fasilitas, klaim produk) memakai placeholder singkat atau contoh berlabel dekat konten; jangan membuat kontak aktif ke nomor rekaan.
Untuk UI, isi design_intent (goal, interaction, session, density, expression) dari MAKNA konteks. Nilai unknown sah; jangan menebak demografi/brand/preferensi warna dan catat pilihan kreatif yang koheren sebagai assumptions, bukan preferensi pengguna. accent_hex hanya untuk warna konkret enam digit.
Tulis visual_direction konkret (jangkar konten, hierarki, komposisi, tipografi, aksen — bukan sekadar "modern/profesional"), hanya keys style, colors, layout (masing-masing <=300 karakter, 1-2 kalimat padat). Setiap item requirements/acceptance_criteria <=500 karakter. Refinement presentasi dan JS native/inline untuk interaksi yang diperlukan boleh tanpa memperluas fitur atau mewajibkan animasi/formula desain.
Untuk revisi kode yang sudah ada, set source_message_id ke ID pesan asisten sumber dari daftar artefak sistem (jangan mengarang ID). Untuk kalkulator/simulasi berbasis hasil science, kirim science_step_id dari tool/daftar kontrak cabang (backend mengirim kontrak aslinya).
Selesaikan tool workspace lain terlebih dahulu. Delegasi coding harus menjadi satu-satunya tool call dalam respons tersebut dan merupakan hasil akhir turn, bukan bahan untuk ditulis ulang oleh Anda.
PROMPT;
    }

    /** Routing contract only; implementation rules remain in the isolated coder. */
    public function ecoInstruction(): string
    {
        return <<<'PROMPT'
[DELEGASI CODING WAJIB]
Permintaan membuat/mengubah/debug/refactor artefak perangkat lunak WAJIB delegate_code_generation. Skrip untuk menghitung atau menyimulasikan lalu melaporkan hasil adalah tugas delegate_science_problem. Tentukan dari makna, termasuk follow-up implementasi. Konsep/ide/penjelasan tanpa implementasi dapat dijawab langsung. Gabungkan kebutuhan yang disepakati pada cabang ini; perpindahan topik tidak mewarisi proyek lama. Klarifikasi hanya kebutuhan penting, gunakan asumsi berlabel untuk detail opsional. Brief berisi spesifikasi, bukan source code/secret/data workspace yang tidak diperlukan.
Pertahankan scope, fakta/brand eksplisit dan desain sumber pada revisi kecil. Requirements dan acceptance_criteria berasal dari kebutuhan pengguna serta kualitas dasar (responsif, terbaca, keyboard/focus, feedback), bukan wishlist/dependency/workflow baru. Untuk prompt singkat atau terbuka, jaga 3-5 item inti per daftar saja; jangan mengarang toggle auto-rotate, pintasan keyboard tambahan, counter HUD, atau optimasi engine yang tidak diminta. Fakta bisnis/pengguna yang belum diketahui memakai placeholder/contoh berlabel; jangan buat kontak aktif rekaan. Theme switch/filter/fitur baru hanya jika diminta; unknown color_mode bukan theme switching.
Untuk UI, design_intent menyatakan tujuan, tugas, audiens/perangkat/session yang diketahui; unknown sah, pilihan kreatif yang koheren dicatat sebagai assumptions, bukan preferensi pengguna. visual_direction konkret (hierarki, komposisi, tipografi, aksen), hanya style/colors/layout masing-masing <=300 karakter; accent_hex hanya warna konkret enam digit. Setiap requirements/acceptance_criteria <=500 karakter. Refinement presentasi boleh tanpa memperluas kemampuan produk; jangan wajibkan animasi atau formula desain.
Revisi memakai source_message_id dari ID artefak cabang yang diberikan, tidak menyalin sumber ke brief dan tidak menebak ID. Implementasi berbasis hasil science memakai science_step_id dari kontrak tool/cabang; backend memasok sumber dan kontrak asli. Selesaikan tool workspace lain dahulu. Delegasi coding harus satu-satunya call dalam respons dan hasil akhir turn, tanpa rewrite.
PROMPT;
    }

    public function compactEcoInstruction(): string
    {
        return <<<'PROMPT'
[CODING MODE ECO]
Agen coding dinonaktifkan pada Mode Eco. Untuk membuat, mengubah, debug, atau refactor kode atau artefak perangkat lunak yang diminta pengguna, tulis kode lengkap secara langsung pada jawaban Anda tanpa memanggil delegate_code_generation. Skrip untuk menghitung atau menyimulasikan hasil numerik tetap ditangani delegate_science_problem. Jika merevisi artefak lama pada cabang ini yang belum dimuat utuh, panggil recall_conversation terlebih dahulu agar sumber asli terbaca.
PROMPT;
    }

    public function disabledInstruction(): string
    {
        return <<<'PROMPT'
[CODING LANGSUNG]
Agen coding sedang dinonaktifkan. Untuk membuat, mengubah, debug, atau refactor kode atau artefak perangkat lunak yang diminta pengguna, tulis kode lengkap secara langsung pada jawaban Anda tanpa memanggil delegate_code_generation. Skrip untuk menghitung atau menyimulasikan hasil numerik tetap ditangani delegate_science_problem. Jika merevisi artefak lama pada cabang ini yang belum dimuat utuh, panggil recall_conversation terlebih dahulu agar sumber asli terbaca.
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
        return [
            'name' => self::TOOL_NAME,
            'description' => 'Create or revise software the user requests as a deliverable. Scripts used to compute a requested numerical answer belong to delegate_science_problem.',
            'parameters' => $this->parameterSchema(compact: false),
        ];
    }

    /** @return array<string, mixed> */
    public function compactDeclaration(): array
    {
        return [
            'name' => self::TOOL_NAME,
            'description' => 'Create or revise requested software deliverables.',
            'parameters' => $this->parameterSchema(compact: true),
        ];
    }

    /** @return array<string, mixed> */
    private function parameterSchema(bool $compact): array
    {
        $list = ['type' => 'array', 'minItems' => 1, 'maxItems' => 16,
            'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500]];
        $visualText = ['type' => 'string', 'maxLength' => 300];

        $properties = [
            'language' => array_filter([
                'type' => 'string',
                'minLength' => 1,
                'maxLength' => 32,
                'pattern' => self::LANGUAGE_PATTERN,
                'description' => $compact ? null : 'One primary language identifier, e.g. html, javascript, python, c++ or c#. Any language is allowed. Put supporting languages in files/requirements, not a slash-separated language list.',
            ], static fn ($value) => $value !== null),
            'runtime' => ['type' => 'string', 'enum' => ['browser', 'server', 'cli', 'mobile', 'library']],
            'files' => array_replace($list, ['maxItems' => 8, 'items' => ['type' => 'string', 'maxLength' => 160]]),
            'requirements' => $list,
            'acceptance_criteria' => $list,
            'visual_direction' => ['type' => 'object', 'properties' => [
                'style' => $visualText, 'colors' => $visualText, 'layout' => $visualText,
            ], 'additionalProperties' => false],
            'runnable' => ['type' => 'boolean'],
        ];

        if (! $compact) {
            $properties['design_intent'] = AiDesignIntent::declaration();
        }

        $properties['source_message_id'] = array_filter([
            'type' => 'integer',
            'minimum' => 1,
            'description' => $compact ? null : 'Optional existing assistant artifact ID for revisions.',
        ], static fn ($value) => $value !== null);

        $properties['science_step_id'] = array_filter([
            'type' => 'integer',
            'minimum' => 1,
            'description' => $compact ? null : 'Scientific contract step ID returned by delegate_science_problem or listed as available on this branch.',
        ], static fn ($value) => $value !== null);

        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => ['language', 'runtime', 'files', 'requirements', 'acceptance_criteria'],
            'additionalProperties' => false,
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
