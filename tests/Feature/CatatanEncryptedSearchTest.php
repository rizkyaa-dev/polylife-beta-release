<?php

use App\Models\Catatan;
use App\Models\User;
use Illuminate\Support\Facades\DB;

test('catatan content is encrypted while manage search can find content tokens', function () {
    $user = User::factory()->create();

    $catatan = Catatan::query()->create([
        'user_id' => $user->id,
        'judul' => 'Rangkuman Mingguan',
        'isi' => 'Materi rahasia tentang struktur data graph traversal.',
        'preview_isi' => Catatan::makePreviewIsi('Materi rahasia tentang struktur data graph traversal.'),
        'tanggal' => '2026-05-10',
        'status_sampah' => false,
    ]);

    $raw = DB::table('catatans')->where('id', $catatan->id)->first();

    expect($raw->isi)->not->toContain('struktur data graph')
        ->and($raw->preview_isi)->toBe('')
        ->and(DB::table('catatan_search_tokens')->where('catatan_id', $catatan->id)->count())->toBeGreaterThan(0);

    $this->actingAs($user)
        ->get(route('catatan.manage', ['q' => 'graph traversal']))
        ->assertOk()
        ->assertSee('Rangkuman Mingguan')
        ->assertDontSee('Materi rahasia tentang struktur data graph traversal.');
});

test('catatan preview toggle stores only preference and renders runtime preview', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('catatan.store'), [
        'judul' => 'Preview Aman',
        'isi' => 'Kalimat privat untuk preview runtime.',
        'tanggal' => '2026-05-10',
        'show_preview' => '1',
    ]);

    $response->assertRedirect(route('catatan.index'));

    $catatan = Catatan::query()->where('judul', 'Preview Aman')->firstOrFail();
    $raw = DB::table('catatans')->where('id', $catatan->id)->first();

    expect($catatan->show_preview)->toBeTrue()
        ->and($catatan->previewForDisplay())->toBe('Kalimat privat untuk preview runtime.')
        ->and($raw->preview_isi)->toBe('')
        ->and($raw->isi)->not->toContain('Kalimat privat');

    $this->actingAs($user)
        ->get(route('catatan.index'))
        ->assertOk()
        ->assertSee('Kalimat privat untuk preview runtime.');
});

test('catatan permanent delete removes database row and search tokens', function () {
    $user = User::factory()->create();
    $catatan = Catatan::query()->create([
        'user_id' => $user->id,
        'judul' => 'Hapus Permanen',
        'isi' => 'Isi yang harus benar benar hilang.',
        'preview_isi' => '',
        'tanggal' => '2026-05-10',
        'status_sampah' => true,
    ]);

    expect(DB::table('catatan_search_tokens')->where('catatan_id', $catatan->id)->count())->toBeGreaterThan(0);

    $this->actingAs($user)
        ->delete(route('catatan.force-delete', $catatan))
        ->assertRedirect(route('catatan.sampah'));

    expect(DB::table('catatans')->where('id', $catatan->id)->exists())->toBeFalse()
        ->and(DB::table('catatan_search_tokens')->where('catatan_id', $catatan->id)->exists())->toBeFalse();
});

test('catatan rail endpoint uses keyset cursor pagination without encrypted content and enforces user scope', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    foreach (range(1, 18) as $i) {
        Catatan::query()->create([
            'user_id' => $owner->id,
            'judul' => $i === 12 ? 'Agenda Khusus Epsilon' : sprintf('Catatan #%02d', $i),
            'isi' => $i === 3 ? 'Rahasia kuantum relativistik unik.' : 'Isi standar catatan.',
            'preview_isi' => '',
            'tanggal' => sprintf('2026-05-%02d', $i),
            'status_sampah' => false,
        ]);
    }

    Catatan::query()->create([
        'user_id' => $owner->id,
        'judul' => 'Catatan Sampah Tersembunyi',
        'isi' => 'Rahasia kuantum relativistik sampah.',
        'preview_isi' => '',
        'tanggal' => '2026-05-20',
        'status_sampah' => true,
    ]);

    Catatan::query()->create([
        'user_id' => $other->id,
        'judul' => 'Catatan Milik Orang Lain',
        'isi' => 'Rahasia kuantum relativistik asing.',
        'preview_isi' => '',
        'tanggal' => '2026-05-21',
        'status_sampah' => false,
    ]);

    $page1 = $this->actingAs($owner)
        ->getJson(route('catatan.rail'))
        ->assertOk()
        ->assertJsonCount(15, 'data')
        ->assertJsonPath('meta.per_page', 15)
        ->assertJsonPath('meta.has_more', true);

    $firstItem = $page1->json('data.0');
    $nextCursor = $page1->json('meta.next_cursor');
    expect($firstItem)->toHaveKeys(['id', 'judul', 'tanggal', 'tanggal_label', 'show_url', 'edit_url', 'destroy_url'])
        ->and($firstItem)->not->toHaveKey('isi')
        ->and($firstItem['judul'])->toBe('Catatan #18')
        ->and($nextCursor)->toBeArray()
        ->and($nextCursor['tanggal'])->toBe('2026-05-04');

    $this->actingAs($owner)
        ->getJson(route('catatan.rail', [
            'cursor_tanggal' => $nextCursor['tanggal'],
            'cursor_id' => $nextCursor['id'],
        ]))
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.judul', 'Catatan #03')
        ->assertJsonPath('meta.has_more', false)
        ->assertJsonPath('meta.next_cursor', null);

    $this->actingAs($owner)
        ->getJson(route('catatan.rail', ['q' => 'kuantum relativistik']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.judul', 'Catatan #03')
        ->assertJsonPath('meta.has_more', false);

    $this->actingAs($owner)
        ->getJson(route('catatan.rail', ['q' => 'Epsilon']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.judul', 'Agenda Khusus Epsilon');

    // Malformed cursor falls back safely to first page
    $this->actingAs($owner)
        ->getJson(route('catatan.rail', ['cursor_tanggal' => 'bad-date', 'cursor_id' => -5]))
        ->assertOk()
        ->assertJsonCount(15, 'data')
        ->assertJsonPath('data.0.judul', 'Catatan #18');
});

test('catatan supports in-page JSON create, update, bulk trash, restore, force delete, and filtered rail scopes', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $createRes = $this->actingAs($owner)
        ->postJson(route('catatan.store'), [
            'judul' => 'Alpha In-Page',
            'tanggal' => '2026-06-01',
            'isi' => 'Isi awal catatan in-page yang terenkripsi.',
            'show_preview' => true,
        ])
        ->assertCreated()
        ->assertJsonPath('data.judul', 'Alpha In-Page')
        ->assertJsonPath('data.show_preview', true)
        ->assertJsonPath('trash_count', 0);

    $id = (int) $createRes->json('data.id');
    $catatan = Catatan::query()->findOrFail($id);

    $this->actingAs($owner)
        ->putJson(route('catatan.update', $catatan), [
            'judul' => 'Beta Updated',
            'tanggal' => '2026-06-02',
            'isi' => 'Isi catatan setelah diperbarui secara in-page.',
            'show_preview' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.judul', 'Beta Updated')
        ->assertJsonPath('data.isi', 'Isi catatan setelah diperbarui secara in-page.');

    // Another user cannot mutate via JSON
    $this->actingAs($other)
        ->putJson(route('catatan.update', $catatan), [
            'judul' => 'Hacked',
            'tanggal' => '2026-06-02',
            'isi' => 'Tidak boleh.',
        ])
        ->assertForbidden();

    // Filtered grid preview never leaks raw isi
    $filtered = $this->actingAs($owner)
        ->getJson(route('catatan.rail', [
            'with_preview' => 1,
            'sort' => 'title_asc',
            'date_from' => '2026-06-01',
            'date_to' => '2026-06-05',
        ]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.judul', 'Beta Updated');

    expect($filtered->json('data.0'))->toHaveKey('preview_isi')
        ->and($filtered->json('data.0'))->not->toHaveKey('isi');

    // Trash via bulkTrash JSON
    $this->actingAs($owner)
        ->postJson(route('catatan.bulk-trash'), [
            'catatan_ids' => [$id],
        ])
        ->assertOk()
        ->assertJsonPath('affected', 1)
        ->assertJsonPath('trash_count', 1);

    // Trash scope lists it
    $this->actingAs($owner)
        ->getJson(route('catatan.rail', ['scope' => 'trash', 'with_preview' => 1]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $id)
        ->assertJsonPath('data.0.status_sampah', true);

    // Restore via JSON
    $this->actingAs($owner)
        ->patchJson(route('catatan.restore', $catatan))
        ->assertOk()
        ->assertJsonPath('trash_count', 0)
        ->assertJsonPath('data.status_sampah', false);

    // Soft delete then permanent delete via JSON
    $this->actingAs($owner)
        ->deleteJson(route('catatan.destroy', $catatan))
        ->assertOk()
        ->assertJsonPath('trash_count', 1);

    $this->actingAs($owner)
        ->deleteJson(route('catatan.force-delete', $catatan))
        ->assertOk()
        ->assertJsonPath('trash_count', 0);

    expect(Catatan::query()->whereKey($id)->exists())->toBeFalse();
});

test('catatan show store update and preview render sanitized markdown with math spans', function () {
    $user = User::factory()->create();
    $markdown = "Lihat [Dokumen](https://docs.google.com/document/d/abc/edit).\n\n1. **Trapezoidal (\$n = 4\$):** \$I \\approx \\frac{1}{2}(44) = \\mathbf{22}\$\n\n<script>alert('xss')</script>";

    $this->postJson(route('catatan.preview'), ['isi' => $markdown])->assertUnauthorized();

    $preview = $this->actingAs($user)
        ->postJson(route('catatan.preview'), ['isi' => $markdown])
        ->assertOk()
        ->json('html');

    expect($preview)
        ->toContain('target="_blank" rel="noopener noreferrer"')
        ->toContain('<ol>')
        ->toContain('data-ai-math="inline"')
        ->toContain('\frac{1}{2}(44)')
        ->not->toContain('<script>');

    $created = $this->actingAs($user)
        ->postJson(route('catatan.store'), [
            'judul' => 'test latex',
            'isi' => $markdown,
            'tanggal' => '2026-12-20',
            'show_preview' => true,
        ])
        ->assertCreated();

    $id = (int) $created->json('data.id');
    expect($created->json('data.rendered_html'))->toContain('data-ai-math="inline"')
        ->not->toContain('<script>');

    $shown = $this->actingAs($user)
        ->getJson(route('catatan.show', $id))
        ->assertOk();

    expect($shown->json('data.rendered_html'))->toContain('target="_blank" rel="noopener noreferrer"')
        ->toContain('data-ai-math="inline"');
});
