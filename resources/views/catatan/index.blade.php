@extends('layouts.app')

@section('page_title')
    <span class="inline-flex flex-wrap items-center gap-2">
        <span data-ws-heading>Catatan Pribadi</span>
        <span class="inline-flex items-center gap-1 rounded-full bg-gray-100 px-2.5 py-0.5 text-[11px] font-medium text-gray-500 dark:bg-slate-800 dark:text-slate-400">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-3 w-3 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.7">
                <path stroke-linecap="round" stroke-linejoin="round" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z" />
            </svg>
            Terenkripsi
        </span>
    </span>
@endsection

@section('page_description')
    <span data-ws-subtitle>Simpan ide, ringkasan, atau hal penting lainnya</span>
@endsection

@section('page_actions')
    @php
        $guestMode = $guestMode ?? false;
    @endphp
    <div class="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap sm:items-center sm:gap-2.5 w-full sm:w-auto md:flex-nowrap">
        <button type="button"
                data-action-manage
                aria-pressed="false"
                @disabled($guestMode)
                class="inline-flex min-h-[40px] sm:min-h-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-xl border border-indigo-200 bg-indigo-50 px-3 sm:px-3.5 py-2 text-sm font-semibold text-indigo-700 transition hover:border-indigo-300 hover:bg-indigo-100 disabled:cursor-not-allowed disabled:border-gray-200 disabled:bg-gray-50 disabled:text-gray-400 dark:border-indigo-500/30 dark:bg-indigo-500/15 dark:text-indigo-200 dark:hover:border-indigo-400/50 dark:hover:bg-indigo-500/25 dark:disabled:border-slate-700 dark:disabled:bg-slate-900 dark:disabled:text-slate-500">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.6">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5m-13.5 5.25h10.5m-7.5 5.25h4.5" />
            </svg>
            <span data-manage-label>Kelola</span>
        </button>

        <button type="button"
                data-action-trash
                aria-pressed="false"
                @disabled($guestMode)
                class="inline-flex min-h-[40px] sm:min-h-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-xl border border-gray-200 bg-white px-3 sm:px-3.5 py-2 text-sm font-semibold text-gray-700 transition hover:border-gray-300 hover:bg-gray-50 disabled:cursor-not-allowed disabled:bg-gray-50 disabled:text-gray-400 dark:border-slate-700 dark:bg-slate-900/60 dark:text-slate-200 dark:hover:border-slate-600 dark:hover:bg-slate-800/70 dark:disabled:bg-slate-900 dark:disabled:text-slate-500">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 shrink-0 text-gray-500 dark:text-slate-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.6">
                <path stroke-linecap="round" stroke-linejoin="round" d="M14.74 9l-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673A2 2 0 0116.166 21H7.834a2 2 0 01-1.994-1.327L4.772 5.79m14.456 0a48.108 48.108 0 00-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 013.478-.397m7.5 0V4.5a2.25 2.25 0 00-2.25-2.25h-3a2.25 2.25 0 00-2.25 2.25v.563m7.5 0a48.667 48.667 0 00-7.5 0" />
            </svg>
            <span data-trash-label>Sampah ({{ $trashCount }})</span>
        </button>

        <button type="button"
                data-action-new
                @disabled($guestMode)
                class="col-span-2 sm:col-span-1 inline-flex min-h-[40px] sm:min-h-0 items-center justify-center gap-1.5 whitespace-nowrap rounded-xl px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:opacity-95 disabled:cursor-not-allowed disabled:bg-gray-300 disabled:text-gray-600"
                style="{{ $guestMode ? '' : 'background-color: #1261DE;' }}">
            {{ $guestMode ? 'Mode baca' : '+ Catatan Baru' }}
        </button>
    </div>
@endsection

@section('content')
    @php
        $guestMode = $guestMode ?? false;
        $hasPagination = is_object($catatans) && method_exists($catatans, 'links');
    @endphp
    <div class="space-y-5"
         data-catatan-workspace
         data-guest-mode="{{ $guestMode ? '1' : '0' }}"
         data-csrf="{{ csrf_token() }}"
         data-rail-url="{{ $guestMode ? '' : route('catatan.rail') }}"
         data-preview-url="{{ $guestMode ? '' : route('catatan.preview') }}"
         data-store-url="{{ $guestMode ? '' : route('catatan.store') }}"
         data-bulk-trash-url="{{ $guestMode ? '' : route('catatan.bulk-trash') }}"
         data-bulk-restore-url="{{ $guestMode ? '' : route('catatan.bulk-restore') }}"
         data-bulk-force-delete-url="{{ $guestMode ? '' : route('catatan.bulk-force-delete') }}"
         data-trash-count="{{ (int) $trashCount }}"
         data-today="{{ now()->format('Y-m-d') }}">

        @if($guestMode)
            <div class="rounded-2xl border border-indigo-200 bg-indigo-50 px-4 py-3 text-xs text-indigo-900 dark:border-indigo-500/30 dark:bg-indigo-500/10 dark:text-indigo-200">
                Mode tamu menonaktifkan tambah, edit, hapus, & kelola. Data contoh bisa disesuaikan lewat <code>storage/app/guest/workspace.json</code>.
            </div>
        @endif

        {{-- ======================== VIEW 1: GRID / KELOLA IN-PAGE ======================== --}}
        <section data-ws-grid-view class="catatan-view space-y-4">
            {{-- Toolbar Kelola: tersembunyi di mode normal agar halaman tetap tenang & lega --}}
            <div data-manage-bar class="hidden rounded-2xl border border-gray-200/80 bg-white p-3.5 shadow-sm dark:border-slate-800 dark:bg-slate-900/80">
                <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
                    <form data-manage-search-form class="relative flex-1 max-w-md" role="search">
                        <label for="catatan-manage-search" class="sr-only">Cari catatan</label>
                        <svg xmlns="http://www.w3.org/2000/svg" class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400 dark:text-slate-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35m1.85-5.15a7 7 0 11-14 0 7 7 0 0114 0z" />
                        </svg>
                        <input id="catatan-manage-search"
                               data-manage-search
                               type="search"
                               maxlength="120"
                               autocomplete="off"
                               placeholder="Cari judul atau isi catatan..."
                               class="w-full rounded-xl border border-gray-200 bg-gray-50/70 py-2 pl-9 pr-8 text-sm text-gray-800 placeholder-gray-400 transition focus:border-indigo-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-indigo-100 dark:border-slate-700 dark:bg-slate-950/50 dark:text-slate-100 dark:placeholder-slate-500 dark:focus:border-indigo-400/70 dark:focus:ring-indigo-500/20">
                    </form>

                    <div class="flex flex-wrap items-center gap-2">
                        <button type="button"
                                data-manage-filter-toggle
                                aria-expanded="false"
                                class="inline-flex h-9 items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-3 text-xs font-semibold text-gray-700 transition hover:border-gray-300 dark:border-slate-700 dark:bg-slate-800/70 dark:text-slate-200 dark:hover:border-slate-600">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.7">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 6h9.75M10.5 6a1.5 1.5 0 11-3 0m3 0a1.5 1.5 0 10-3 0M3.75 6H7.5m3 12h9.75m-9.75 0a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m-3.75 0H7.5m9-6h3.75m-3.75 0a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m-9.75 0h9.75" />
                            </svg>
                            Filter
                        </button>

                        <label class="inline-flex h-9 cursor-pointer items-center gap-2 rounded-xl border border-gray-200 bg-white px-3 text-xs font-semibold text-gray-700 dark:border-slate-700 dark:bg-slate-800/70 dark:text-slate-200">
                            <input type="checkbox"
                                   data-manage-select-all
                                   class="h-3.5 w-3.5 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-slate-600 dark:bg-slate-900">
                            Pilih semua
                        </label>

                        <span class="text-xs font-medium text-gray-500 dark:text-slate-400">
                            <span data-manage-selected-count>0</span> dipilih
                        </span>

                        <button type="button"
                                data-manage-bulk-trash
                                disabled
                                class="inline-flex h-9 items-center rounded-xl bg-rose-600 px-3 text-xs font-semibold text-white transition hover:bg-rose-500 disabled:cursor-not-allowed disabled:bg-rose-300 dark:disabled:bg-rose-900/40 dark:disabled:text-rose-200/60">
                            Ke Sampah
                        </button>
                    </div>
                </div>

                {{-- Filter lanjutan (progressive disclosure) --}}
                <div data-manage-filters class="hidden mt-3 grid grid-cols-1 gap-2.5 border-t border-gray-100 pt-3 sm:grid-cols-2 lg:grid-cols-4 dark:border-slate-800">
                    <div>
                        <label for="catatan-filter-from" class="mb-1 block text-[11px] font-medium text-gray-500 dark:text-slate-400">Dari tanggal</label>
                        <input id="catatan-filter-from"
                               data-manage-date-from
                               type="date"
                               class="w-full rounded-xl border border-gray-200 bg-white px-3 py-1.5 text-xs text-gray-800 focus:border-indigo-400 focus:outline-none focus:ring-2 focus:ring-indigo-100 dark:border-slate-700 dark:bg-slate-950/60 dark:text-slate-100 dark:focus:border-indigo-400/70 dark:focus:ring-indigo-500/20">
                    </div>
                    <div>
                        <label for="catatan-filter-to" class="mb-1 block text-[11px] font-medium text-gray-500 dark:text-slate-400">Sampai tanggal</label>
                        <input id="catatan-filter-to"
                               data-manage-date-to
                               type="date"
                               class="w-full rounded-xl border border-gray-200 bg-white px-3 py-1.5 text-xs text-gray-800 focus:border-indigo-400 focus:outline-none focus:ring-2 focus:ring-indigo-100 dark:border-slate-700 dark:bg-slate-950/60 dark:text-slate-100 dark:focus:border-indigo-400/70 dark:focus:ring-indigo-500/20">
                    </div>
                    <div>
                        <label for="catatan-filter-sort" class="mb-1 block text-[11px] font-medium text-gray-500 dark:text-slate-400">Urutkan</label>
                        <select id="catatan-filter-sort"
                                data-manage-sort
                                class="w-full rounded-xl border border-gray-200 bg-white px-3 py-1.5 text-xs text-gray-800 focus:border-indigo-400 focus:outline-none focus:ring-2 focus:ring-indigo-100 dark:border-slate-700 dark:bg-slate-950/60 dark:text-slate-100 dark:focus:border-indigo-400/70 dark:focus:ring-indigo-500/20">
                            <option value="latest">Terbaru</option>
                            <option value="oldest">Terlama</option>
                            <option value="title_asc">Judul A–Z</option>
                            <option value="title_desc">Judul Z–A</option>
                        </select>
                    </div>
                    <div class="flex items-end gap-2">
                        <button type="button"
                                data-manage-apply
                                class="inline-flex h-[34px] flex-1 items-center justify-center rounded-xl bg-indigo-600 px-3 text-xs font-semibold text-white transition hover:bg-indigo-500">
                            Terapkan
                        </button>
                        <button type="button"
                                data-manage-reset
                                class="inline-flex h-[34px] items-center justify-center rounded-xl border border-gray-200 px-3 text-xs font-semibold text-gray-600 transition hover:border-gray-300 dark:border-slate-700 dark:text-slate-300 dark:hover:border-slate-600">
                            Reset
                        </button>
                    </div>
                </div>
            </div>

            {{-- Loading bar tipis untuk filter/sort di mode Kelola --}}
            <div data-grid-loading class="hidden items-center justify-center gap-2 py-8 text-sm text-gray-500 dark:text-slate-400">
                <span class="h-4 w-4 animate-spin rounded-full border-2 border-indigo-400 border-t-transparent"></span>
                <span>Memuat catatan...</span>
            </div>

            {{-- Empty state --}}
            <div data-grid-empty class="{{ $catatans->count() === 0 ? '' : 'hidden' }} rounded-2xl border border-dashed border-gray-200 bg-white p-10 text-center text-gray-500 dark:border-slate-700 dark:bg-slate-900/50 dark:text-slate-400">
                <p data-grid-empty-text class="text-sm">Belum ada catatan. Mulai tulis hal penting dengan klik <span class="font-semibold text-gray-700 dark:text-slate-200">+ Catatan Baru</span>.</p>
            </div>

            {{-- Grid Kartu Seragam --}}
            <div data-catatan-grid class="catatan-grid grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3 items-stretch {{ $catatans->count() === 0 ? 'hidden' : '' }}">
                @foreach ($catatans as $catatan)
                    @php
                        $catatanTanggal = \Illuminate\Support\Carbon::parse($catatan->tanggal)->format('Y-m-d');
                        $catatanDateLabel = \Illuminate\Support\Carbon::parse($catatan->tanggal)->translatedFormat('d M Y');
                        $catatanPreviewText = $catatan->previewForDisplay() !== '' ? $catatan->previewForDisplay() : 'Preview disembunyikan';
                    @endphp
                    <article data-catatan-card
                             tabindex="0"
                             data-catatan-id="{{ $catatan->id }}"
                             data-catatan-title="{{ $catatan->judul }}"
                             data-catatan-tanggal="{{ $catatanTanggal }}"
                             data-catatan-date="{{ $catatanDateLabel }}"
                             data-catatan-preview="{{ $catatanPreviewText }}"
                             data-catatan-show-preview="{{ $catatan->show_preview ? '1' : '0' }}"
                             data-catatan-url="{{ $guestMode ? '' : route('catatan.show', $catatan) }}"
                             data-catatan-edit-url="{{ $guestMode ? '' : route('catatan.edit', $catatan) }}"
                             data-catatan-destroy-url="{{ $guestMode ? '' : route('catatan.destroy', $catatan) }}"
                             class="group flex h-full min-w-0 cursor-pointer flex-col rounded-2xl border border-gray-100 bg-white p-4 sm:p-5 shadow-sm transition hover:border-indigo-200 hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-indigo-300 dark:border-slate-800 dark:bg-slate-900/90 dark:hover:border-indigo-500/40">
                        <div class="flex items-center justify-between gap-3 text-xs text-gray-500">
                            <div class="flex min-w-0 items-center gap-2.5">
                                <input type="checkbox"
                                       data-card-checkbox
                                       value="{{ $catatan->id }}"
                                       aria-label="Pilih catatan {{ $catatan->judul }}"
                                       class="manage-only hidden h-4 w-4 shrink-0 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-slate-600 dark:bg-slate-900">
                                <span class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full bg-indigo-50 px-3 py-1 font-semibold text-indigo-600 dark:border dark:border-indigo-500/20 dark:bg-indigo-500/15 dark:text-indigo-200">
                                    {{ $catatanDateLabel }}
                                </span>
                            </div>
                            <button type="button"
                                    class="manage-hide inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-indigo-100 bg-indigo-50 text-indigo-600 transition hover:border-indigo-200 hover:bg-indigo-100/70 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-indigo-300 dark:border-indigo-500/25 dark:bg-indigo-500/10 dark:text-indigo-200 dark:hover:border-indigo-400/50 dark:hover:bg-indigo-500/20"
                                    data-catatan-toggle
                                    aria-label="Buka catatan {{ $catatan->judul }}">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.6">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 3.75v4.5m0-4.5h4.5m-4.5 0L9 9M3.75 20.25v-4.5m0 4.5h4.5m-4.5 0L9 15M20.25 3.75h-4.5m4.5 0v4.5m0-4.5L15 9m5.25 11.25h-4.5m4.5 0v-4.5m0 4.5L15 15" />
                                </svg>
                            </button>
                        </div>
                        <h3 class="mt-4 text-base sm:text-lg font-semibold text-gray-900 line-clamp-2 break-words catatan-title dark:text-slate-100">{{ $catatan->judul }}</h3>
                        <div class="mt-2 mb-4 flex-1 text-sm text-gray-600 dark:text-slate-400">
                            <p class="line-clamp-3 break-words catatan-preview">{{ $catatanPreviewText }}</p>
                        </div>
                        @unless($guestMode)
                            <div class="mt-auto flex items-center justify-between gap-3 border-t border-gray-100 pt-3 text-sm dark:border-slate-800">
                                <button type="button"
                                        data-card-edit
                                        class="inline-flex min-h-[34px] items-center gap-1.5 font-semibold text-indigo-600 transition hover:text-indigo-800 dark:text-indigo-300 dark:hover:text-indigo-200">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536m-2.036-5.036l-9.193 9.193a2 2 0 00-.512.878l-.708 2.829 2.829-.707a2 2 0 00.878-.512l9.193-9.193a1.5 1.5 0 000-2.121z" />
                                    </svg>
                                    Edit
                                </button>
                                <button type="button"
                                        data-card-delete
                                        class="inline-flex min-h-[34px] items-center font-semibold text-rose-600 transition hover:text-rose-700 dark:text-rose-400 dark:hover:text-rose-300">
                                    Hapus
                                </button>
                            </div>
                        @endunless
                    </article>
                @endforeach
            </div>

            {{-- Load more untuk hasil filter mode kelola --}}
            <div data-grid-filter-more-wrap class="hidden pt-2 text-center">
                <button type="button"
                        data-grid-filter-more
                        class="inline-flex items-center justify-center rounded-xl border border-gray-200 bg-white px-4 py-2 text-xs font-semibold text-gray-700 transition hover:border-indigo-200 hover:text-indigo-600 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 dark:hover:border-indigo-500/40 dark:hover:text-indigo-200">
                    Muat lebih banyak
                </button>
            </div>

            @if ($hasPagination)
                <div data-ssr-pagination class="pt-2">
                    {{ $catatans->links() }}
                </div>
            @endif
        </section>

        {{-- ======================== VIEW 2: SPLIT WORKSPACE IN-PAGE (BACA / TAMBAH / EDIT + RAIL) ======================== --}}
        <section data-catatan-reader
                 data-expand-direction="from-center"
                 class="catatan-split hidden lg:items-start lg:gap-4 xl:gap-5">

            {{-- Panel Kiri: Baca atau Editor Dokumen (tanpa pop-up, langsung di halaman) --}}
            <div data-catatan-reader-panel
                 class="catatan-split-panel flex min-h-[calc(100dvh-135px)] flex-col overflow-hidden rounded-2xl border border-gray-200/80 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900/95">

                {{-- Sub-mode: BACA --}}
                <div data-pane-read class="flex min-h-0 flex-1 flex-col">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-3 sm:px-6 dark:border-slate-800">
                        <div class="flex min-w-0 items-center gap-2">
                            <button type="button"
                                    data-reader-close
                                    class="inline-flex h-8 items-center gap-1 rounded-xl border border-gray-200 bg-white px-2.5 text-xs font-semibold text-gray-600 transition hover:border-gray-300 hover:text-gray-900 dark:border-slate-700 dark:bg-slate-800/70 dark:text-slate-300 dark:hover:border-slate-600 dark:hover:text-white">
                                &larr; <span class="hidden sm:inline">Semua</span>
                            </button>
                            <span data-reader-date class="inline-flex shrink-0 items-center whitespace-nowrap rounded-full bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-600 dark:border dark:border-indigo-500/20 dark:bg-indigo-500/15 dark:text-indigo-200">-</span>
                        </div>

                        <div class="flex shrink-0 items-center gap-1.5 sm:gap-2">
                            <button type="button"
                                    data-reader-rail-toggle
                                    aria-controls="catatan-reader-rail"
                                    aria-expanded="false"
                                    class="inline-flex h-8 items-center gap-1.5 rounded-xl border border-gray-200 bg-white px-2.5 text-xs font-semibold text-gray-700 transition hover:border-indigo-200 hover:text-indigo-600 lg:hidden dark:border-slate-700 dark:bg-slate-800/80 dark:text-slate-200">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.6">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5m-16.5 5.25h16.5m-16.5 5.25h10.5" />
                                </svg>
                                Daftar
                            </button>
                            @unless($guestMode)
                                <button type="button"
                                        data-reader-edit
                                        class="inline-flex h-8 items-center gap-1.5 rounded-xl border border-indigo-200 bg-indigo-50 px-3 text-xs font-semibold text-indigo-700 transition hover:border-indigo-300 hover:bg-indigo-100 dark:border-indigo-500/30 dark:bg-indigo-500/15 dark:text-indigo-200 dark:hover:border-indigo-400/50 dark:hover:bg-indigo-500/25">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.6">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536m-2.036-5.036l-9.193 9.193a2 2 0 00-.512.878l-.708 2.829 2.829-.707a2 2 0 00.878-.512l9.193-9.193a1.5 1.5 0 000-2.121z" />
                                    </svg>
                                    Edit
                                </button>
                                <button type="button"
                                        data-reader-delete
                                        class="inline-flex h-8 items-center rounded-xl border border-rose-200 bg-rose-50 px-3 text-xs font-semibold text-rose-700 transition hover:border-rose-300 hover:bg-rose-100 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-300 dark:hover:border-rose-400/50 dark:hover:bg-rose-500/20">
                                    Hapus
                                </button>
                            @endunless
                        </div>
                    </div>

                    <article data-reader-body class="min-h-0 flex-1 overflow-y-auto px-5 py-6 sm:px-8 sm:py-7 lg:px-10">
                        <div class="w-full">
                            <h2 id="catatan-reader-title"
                                data-reader-title
                                class="text-2xl font-bold leading-tight tracking-tight text-gray-900 break-words sm:text-3xl dark:text-white">
                                Memuat...
                            </h2>
                            <div class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs leading-4 text-gray-500 dark:text-slate-400">
                                <span data-reader-meta></span>
                                <span aria-hidden="true" class="opacity-50">&middot;</span>
                                <label class="inline-flex cursor-pointer items-center gap-1.5 text-xs leading-4 text-gray-500 transition hover:text-gray-700 dark:text-slate-400 dark:hover:text-slate-200">
                                    <input data-reader-show-raw
                                           type="checkbox"
                                           class="h-3 w-3 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-slate-600 dark:bg-slate-900">
                                    <span>Show raw</span>
                                </label>
                            </div>
                            <div class="my-5 border-t border-gray-100 dark:border-slate-800"></div>

                            <div data-reader-loading class="hidden space-y-3 py-1" aria-live="polite">
                                <div class="h-4 w-11/12 animate-pulse rounded-lg bg-slate-200 dark:bg-slate-800"></div>
                                <div class="h-4 w-full animate-pulse rounded-lg bg-slate-200 dark:bg-slate-800"></div>
                                <div class="h-4 w-4/5 animate-pulse rounded-lg bg-slate-200 dark:bg-slate-800"></div>
                                <div class="h-4 w-2/3 animate-pulse rounded-lg bg-slate-200 dark:bg-slate-800"></div>
                            </div>

                            <div data-reader-error class="hidden rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-200">
                                <p>Gagal memuat isi catatan.</p>
                                <button type="button" data-reader-retry class="mt-2 inline-flex items-center rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-rose-500">
                                    Coba lagi
                                </button>
                            </div>

                            <div data-reader-content class="catatan-rendered break-words text-[15px] leading-7 text-gray-700 dark:text-slate-200"></div>
                            <div data-reader-raw class="hidden whitespace-pre-wrap break-words text-[15px] leading-7 text-gray-700 dark:text-slate-200"></div>
                        </div>
                    </article>
                </div>

                {{-- Sub-mode: TAMBAH / EDIT (tampilan disamakan 1:1 dengan mode Baca) --}}
                @unless($guestMode)
                    <form data-pane-editor class="hidden min-h-0 flex-1 flex-col" novalidate>
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-3 sm:px-6 dark:border-slate-800">
                            <div class="flex min-w-0 items-center gap-2">
                                <button type="button"
                                        data-editor-back
                                        class="inline-flex h-8 items-center gap-1 rounded-xl border border-gray-200 bg-white px-2.5 text-xs font-semibold text-gray-600 transition hover:border-gray-300 hover:text-gray-900 dark:border-slate-700 dark:bg-slate-800/70 dark:text-slate-300 dark:hover:border-slate-600 dark:hover:text-white">
                                    &larr; <span class="hidden sm:inline">Semua</span>
                                </button>
                                <label class="relative inline-flex shrink-0 cursor-pointer items-center whitespace-nowrap rounded-full bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-600 transition hover:bg-indigo-100 dark:border dark:border-indigo-500/20 dark:bg-indigo-500/15 dark:text-indigo-200 dark:hover:border-indigo-400/40"
                                       title="Ubah tanggal catatan">
                                    <span data-editor-date-pill>-</span>
                                    <input data-editor-tanggal
                                           type="date"
                                           required
                                           aria-label="Tanggal catatan"
                                           class="absolute inset-0 h-full w-full cursor-pointer opacity-0">
                                </label>
                            </div>

                            <div class="flex shrink-0 items-center gap-1.5 sm:gap-2">
                                <button type="submit"
                                        data-editor-save
                                        class="inline-flex h-8 items-center gap-1.5 rounded-xl px-3 text-xs font-semibold text-white shadow-sm transition hover:opacity-95 disabled:opacity-60"
                                        style="background-color: #1261DE;">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5" />
                                    </svg>
                                    <span data-editor-save-label>Simpan</span>
                                </button>
                                <button type="button"
                                        data-editor-cancel
                                        class="inline-flex h-8 items-center rounded-xl border border-rose-200 bg-rose-50 px-3 text-xs font-semibold text-rose-700 transition hover:border-rose-300 hover:bg-rose-100 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-300 dark:hover:border-rose-400/50 dark:hover:bg-rose-500/20">
                                    Batal
                                </button>
                            </div>
                        </div>

                        <div class="min-h-0 flex-1 overflow-y-auto px-5 py-6 sm:px-8 sm:py-7 lg:px-10">
                            <div class="w-full">
                                <div data-editor-alert class="mb-4 hidden rounded-xl border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs text-rose-700 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-200"></div>

                                <label for="catatan-editor-judul" class="sr-only">Judul catatan</label>
                                <input id="catatan-editor-judul"
                                       data-editor-judul
                                       type="text"
                                       maxlength="150"
                                       required
                                       spellcheck="false"
                                       placeholder="Judul catatan..."
                                       class="catatan-doc-input catatan-doc-title m-0 block w-full border-0 bg-transparent p-0 text-2xl font-bold leading-tight tracking-tight text-gray-900 placeholder-gray-300 focus:outline-none focus:ring-0 sm:text-3xl dark:text-white dark:placeholder-slate-600">
                                <p data-editor-err-judul class="mt-1 hidden text-xs text-rose-600 dark:text-rose-400"></p>

                                <div class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs leading-4 text-gray-500 dark:text-slate-400">
                                    <button type="button"
                                            data-editor-date-trigger
                                            class="inline-flex items-center p-0 text-xs leading-4 text-gray-500 transition hover:text-gray-700 dark:text-slate-400 dark:hover:text-slate-200">
                                        <span data-editor-meta-date>Tanggal catatan · -</span>
                                    </button>
                                    <span aria-hidden="true" class="opacity-50">&middot;</span>
                                    <label class="inline-flex cursor-pointer items-center gap-1.5 text-xs leading-4 text-gray-500 transition hover:text-gray-700 dark:text-slate-400 dark:hover:text-slate-200">
                                        <input data-editor-show-preview
                                               type="checkbox"
                                               checked
                                               class="h-3 w-3 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-slate-600 dark:bg-slate-900">
                                        <span>Tampilkan preview</span>
                                    </label>
                                    <span aria-hidden="true" class="opacity-50">&middot;</span>
                                    <label class="inline-flex cursor-pointer items-center gap-1.5 text-xs leading-4 text-gray-500 transition hover:text-gray-700 dark:text-slate-400 dark:hover:text-slate-200">
                                        <input data-editor-show-raw
                                               type="checkbox"
                                               class="h-3 w-3 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-slate-600 dark:bg-slate-900">
                                        <span>Show raw</span>
                                    </label>
                                    <p data-editor-err-tanggal class="hidden w-full text-xs text-rose-600 dark:text-rose-400"></p>
                                </div>

                                <div class="my-5 border-t border-gray-100 dark:border-slate-800"></div>

                                <div data-editor-preview
                                     tabindex="0"
                                     role="textbox"
                                     aria-multiline="true"
                                     aria-label="Isi catatan"
                                     title="Klik untuk mengedit teks mentah"
                                     class="catatan-rendered hidden min-h-[420px] cursor-text break-words text-[15px] leading-7 text-gray-700 focus:outline-none dark:text-slate-200"></div>
                                <label for="catatan-editor-isi" class="sr-only">Isi catatan</label>
                                <textarea id="catatan-editor-isi"
                                          data-editor-isi
                                          rows="12"
                                          spellcheck="false"
                                          placeholder="Mulai menulis di sini..."
                                          class="catatan-doc-input m-0 block min-h-[420px] w-full resize-none overflow-hidden border-0 bg-transparent p-0 text-[15px] leading-7 text-gray-700 placeholder-gray-300 focus:outline-none focus:ring-0 dark:text-slate-200 dark:placeholder-slate-600"></textarea>
                                <p data-editor-err-isi class="mt-1 hidden text-xs text-rose-600 dark:text-rose-400"></p>
                            </div>
                        </div>
                    </form>
                @endunless
            </div>

            {{-- Panel Kanan: Rail Daftar Catatan Sticky (Gaya Kartu Rail /profile) --}}
            <aside id="catatan-reader-rail"
                   data-reader-rail
                   class="catatan-split-rail hidden min-h-0 flex-col overflow-hidden rounded-2xl border border-gray-200/80 bg-white shadow-sm lg:sticky lg:top-5 lg:flex lg:max-h-[calc(100dvh-105px)] dark:border-slate-800 dark:bg-slate-900">
                <div class="shrink-0 space-y-3 border-b border-gray-100 p-4 dark:border-slate-800">
                    <div class="flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <h3 class="truncate text-sm font-bold text-gray-900 dark:text-slate-100">Daftar Catatan</h3>
                            <p data-rail-count class="mt-0.5 text-[11px] text-gray-500 dark:text-slate-400">Memuat daftar...</p>
                        </div>
                        <div class="flex shrink-0 items-center gap-1.5">
                            @unless($guestMode)
                                <button type="button"
                                        data-rail-new
                                        title="Catatan baru"
                                        aria-label="Buat catatan baru"
                                        class="inline-flex h-8 w-8 items-center justify-center rounded-xl border border-gray-200 bg-white text-gray-600 transition hover:border-indigo-300 hover:text-indigo-600 dark:border-slate-700 dark:bg-slate-800/70 dark:text-slate-300 dark:hover:border-indigo-500/40 dark:hover:text-indigo-200">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                                    </svg>
                                </button>
                            @endunless
                            <button type="button"
                                    data-reader-rail-close
                                    aria-label="Kembali ke catatan"
                                    class="inline-flex h-8 items-center gap-1 rounded-xl border border-gray-200 bg-white px-2.5 text-xs font-semibold text-gray-600 hover:text-gray-900 lg:hidden dark:border-slate-700 dark:bg-slate-800 dark:text-slate-300 dark:hover:text-white">
                                &larr; Catatan
                            </button>
                        </div>
                    </div>

                    <form data-rail-search-form class="relative" role="search">
                        <label for="catatan-rail-search" class="sr-only">Cari catatan</label>
                        <svg xmlns="http://www.w3.org/2000/svg" class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400 dark:text-slate-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35m1.85-5.15a7 7 0 11-14 0 7 7 0 0114 0z" />
                        </svg>
                        <input id="catatan-rail-search"
                               data-rail-search-input
                               type="search"
                               maxlength="120"
                               autocomplete="off"
                               placeholder="Cari judul atau isi..."
                               class="w-full rounded-xl border border-gray-200 bg-gray-50/70 py-2 pl-9 pr-8 text-xs text-gray-800 placeholder-gray-400 transition focus:border-indigo-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-indigo-100 dark:border-slate-700 dark:bg-slate-950/60 dark:text-slate-100 dark:placeholder-slate-500 dark:focus:border-indigo-400/70 dark:focus:ring-indigo-500/20">
                        <button type="button"
                                data-rail-search-clear
                                aria-label="Hapus pencarian"
                                class="hidden absolute right-2 top-1/2 h-5 w-5 -translate-y-1/2 items-center justify-center rounded-full text-gray-400 hover:bg-gray-100 hover:text-gray-700 dark:text-slate-500 dark:hover:bg-slate-800 dark:hover:text-slate-200">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </form>
                </div>

                <div data-rail-list-wrap class="min-h-0 flex-1 overflow-y-auto overscroll-contain p-2.5 max-h-[65dvh] lg:max-h-none">
                    <nav data-rail-list aria-label="Daftar catatan" class="space-y-1.5"></nav>

                    <div class="pt-2.5 pb-1 text-center">
                        <div data-rail-loading class="hidden items-center justify-center gap-2 py-2 text-xs text-gray-500 dark:text-slate-400">
                            <span class="h-3.5 w-3.5 animate-spin rounded-full border-2 border-indigo-400 border-t-transparent"></span>
                            <span>Memuat catatan...</span>
                        </div>
                        <div data-rail-error class="hidden rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-200">
                            <p>Gagal memuat daftar catatan.</p>
                            <button type="button" data-rail-retry class="mt-1.5 font-semibold underline hover:no-underline">Coba lagi</button>
                        </div>
                        <p data-rail-empty class="hidden py-6 text-xs text-gray-500 dark:text-slate-400">Tidak ada catatan yang cocok.</p>
                        <button type="button"
                                data-rail-load-more
                                class="hidden w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-xs font-semibold text-gray-700 transition hover:border-indigo-200 hover:text-indigo-600 dark:border-slate-700 dark:bg-slate-800/60 dark:text-slate-200 dark:hover:border-indigo-500/40 dark:hover:text-indigo-200">
                            Muat lebih banyak
                        </button>
                        <p data-rail-cap class="hidden py-2 text-[11px] text-amber-600 dark:text-amber-300">Menampilkan 300 catatan terbaru. Gunakan pencarian untuk lainnya.</p>
                        <p data-rail-end class="hidden py-2 text-[11px] text-gray-400 dark:text-slate-500">Semua catatan ditampilkan</p>
                        <div data-rail-sentinel class="h-px w-full" aria-hidden="true"></div>
                    </div>
                </div>
            </aside>
        </section>

        {{-- ======================== VIEW 3: SAMPAH IN-PAGE ======================== --}}
        @unless($guestMode)
            <section data-ws-trash-view class="hidden space-y-4">
                <div class="flex flex-col gap-3 rounded-2xl border border-gray-200/80 bg-white p-3.5 shadow-sm sm:flex-row sm:items-center sm:justify-between dark:border-slate-800 dark:bg-slate-900/80">
                    <div class="flex flex-wrap items-center gap-2.5">
                        <button type="button"
                                data-trash-back
                                class="inline-flex h-9 items-center gap-1 rounded-xl border border-gray-200 bg-white px-3 text-xs font-semibold text-gray-700 transition hover:border-gray-300 dark:border-slate-700 dark:bg-slate-800/70 dark:text-slate-200">
                            &larr; Catatan
                        </button>
                        <label class="inline-flex h-9 cursor-pointer items-center gap-2 rounded-xl border border-gray-200 bg-white px-3 text-xs font-semibold text-gray-700 dark:border-slate-700 dark:bg-slate-800/70 dark:text-slate-200">
                            <input type="checkbox"
                                   data-trash-select-all
                                   class="h-3.5 w-3.5 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-slate-600 dark:bg-slate-900">
                            Pilih semua
                        </label>
                        <span class="text-xs text-gray-500 dark:text-slate-400">
                            <span data-trash-selected-count>0</span> dipilih
                        </span>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <button type="button"
                                data-trash-bulk-restore
                                disabled
                                class="inline-flex h-9 items-center rounded-xl bg-emerald-600 px-3 text-xs font-semibold text-white transition hover:bg-emerald-500 disabled:cursor-not-allowed disabled:bg-emerald-300 dark:disabled:bg-emerald-900/40 dark:disabled:text-emerald-200/60">
                            Pulihkan
                        </button>
                        <button type="button"
                                data-trash-bulk-delete
                                disabled
                                class="inline-flex h-9 items-center rounded-xl bg-rose-600 px-3 text-xs font-semibold text-white transition hover:bg-rose-500 disabled:cursor-not-allowed disabled:bg-rose-300 dark:disabled:bg-rose-900/40 dark:disabled:text-rose-200/60">
                            Hapus Permanen
                        </button>
                    </div>
                </div>

                <div data-trash-loading class="hidden items-center justify-center gap-2 py-8 text-sm text-gray-500 dark:text-slate-400">
                    <span class="h-4 w-4 animate-spin rounded-full border-2 border-indigo-400 border-t-transparent"></span>
                    <span>Memuat sampah...</span>
                </div>

                <div data-trash-empty class="hidden rounded-2xl border border-dashed border-gray-200 bg-white p-10 text-center text-sm text-gray-500 dark:border-slate-700 dark:bg-slate-900/50 dark:text-slate-400">
                    Sampah kosong. Catatan yang dihapus sementara akan muncul di sini.
                </div>

                <div data-trash-list class="space-y-2.5"></div>

                <div data-trash-more-wrap class="hidden pt-2 text-center">
                    <button type="button"
                            data-trash-more
                            class="inline-flex items-center justify-center rounded-xl border border-gray-200 bg-white px-4 py-2 text-xs font-semibold text-gray-700 transition hover:border-indigo-200 hover:text-indigo-600 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200">
                        Muat lebih banyak
                    </button>
                </div>
            </section>
        @endunless

        {{-- Toast feedback ringan (non-blocking) --}}
        <div data-ws-toast
             role="status"
             aria-live="polite"
             class="pointer-events-none fixed bottom-5 left-1/2 z-40 hidden -translate-x-1/2 items-center gap-2 rounded-xl border px-4 py-2.5 text-xs font-semibold shadow-lg transition-opacity duration-200 opacity-0"></div>
    </div>
@endsection

@push('styles')
    <style>
        [data-catatan-grid] {
            grid-auto-flow: row dense;
        }
        [data-catatan-card] {
            position: relative;
            height: 100%;
            min-width: 0;
        }
        [data-catatan-card] .catatan-title {
            line-height: 1.375;
            min-height: 2.75em;
        }
        [data-catatan-card] .catatan-preview {
            line-height: 1.5rem;
            min-height: 4.5rem;
        }

        /* Mode Kelola toggle bersih */
        [data-catatan-workspace].is-managing .manage-only {
            display: inline-block;
        }
        [data-catatan-workspace].is-managing .manage-hide {
            display: none;
        }
        [data-catatan-workspace].is-managing [data-catatan-card].is-selected {
            border-color: rgb(99 102 241);
            box-shadow: 0 0 0 2px rgba(99, 102, 241, 0.18);
        }

        /* Beri ruang kerja & header lebih lega khusus halaman catatan tanpa mengubah layout halaman lain */
        [data-app-shell-content]:has([data-catatan-workspace]) .max-w-7xl {
            max-width: min(1680px, 100%);
        }
        [data-app-shell-content]:has([data-catatan-workspace]) > main > div {
            padding-top: 1.25rem;
            padding-bottom: 1.25rem;
        }

        /* In-page Split Workspace (tanpa modal / backdrop) */
        .catatan-split:not(.hidden) {
            display: grid;
            grid-template-columns: minmax(0, 1fr);
            gap: 1rem;
        }
        @media (min-width: 1024px) {
            .catatan-split:not(.hidden) {
                grid-template-columns: minmax(0, 1fr) 268px;
                gap: 1rem;
            }
        }
        @media (min-width: 1280px) {
            .catatan-split:not(.hidden) {
                grid-template-columns: minmax(0, 1fr) 290px;
                gap: 1.25rem;
            }
        }
        @media (min-width: 1536px) {
            .catatan-split:not(.hidden) {
                grid-template-columns: minmax(0, 1fr) 310px;
            }
        }

        /* Seamless document-style editor inputs (identik dengan mode Baca; kalahkan selector global dark input app.css) */
        .catatan-doc-input,
        html.dark input.catatan-doc-input:not([type='checkbox']),
        html.dark textarea.catatan-doc-input,
        .catatan-doc-input:focus,
        html.dark input.catatan-doc-input:not([type='checkbox']):focus,
        html.dark textarea.catatan-doc-input:focus {
            background-color: transparent !important;
            border-color: transparent !important;
            box-shadow: none !important;
            outline: none !important;
        }
        .catatan-doc-title {
            line-height: 1.25;
        }
        @media (min-width: 640px) {
            .catatan-doc-title {
                line-height: 2.25rem;
            }
        }

        /* Rich Markdown + LaTeX (KaTeX) typography selaras dengan AI workspace */
        .catatan-rendered > :first-child { margin-top: 0; }
        .catatan-rendered > :last-child { margin-bottom: 0; }
        .catatan-rendered p + p,
        .catatan-rendered :is(ul, ol, pre, blockquote, .catatan-table-scroll) {
            margin-top: 0.85rem;
        }
        .catatan-rendered ul { padding-left: 1.4rem; list-style: disc; }
        .catatan-rendered ol { padding-left: 2.25rem; list-style: decimal; }
        .catatan-rendered li + li { margin-top: 0.35rem; }
        .catatan-rendered li::marker { color: #64748b; }
        html.dark .catatan-rendered li::marker { color: #94a3b8; }
        .catatan-rendered :is(h1, h2, h3, h4) {
            margin-top: 1.15rem;
            margin-bottom: 0.4rem;
            font-weight: 700;
            line-height: 1.35;
            color: #111827;
        }
        html.dark .catatan-rendered :is(h1, h2, h3, h4) { color: #f8fafc; }
        .catatan-rendered h1 { font-size: 1.35rem; }
        .catatan-rendered h2 { font-size: 1.15rem; }
        .catatan-rendered :is(h3, h4) { font-size: 1rem; }
        .catatan-rendered strong { font-weight: 700; color: #111827; }
        html.dark .catatan-rendered strong { color: #f8fafc; }
        .catatan-rendered em { font-style: italic; }
        .catatan-rendered a {
            color: #2563eb;
            text-decoration: underline;
            text-underline-offset: 0.18em;
        }
        .catatan-rendered a:hover { color: #1d4ed8; }
        html.dark .catatan-rendered a { color: #818cf8; }
        html.dark .catatan-rendered a:hover { color: #a5b4fc; }
        .catatan-rendered code {
            padding: 0.12rem 0.35rem;
            border-radius: 0.35rem;
            background: rgba(148, 163, 184, 0.16);
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 0.875em;
        }
        .catatan-rendered pre {
            overflow-x: auto;
            padding: 0.85rem 1rem;
            border: 1px solid #e2e8f0;
            border-radius: 0.75rem;
            background: #f8fafc;
        }
        html.dark .catatan-rendered pre {
            border-color: #1e293b;
            background: #020617;
        }
        .catatan-rendered pre code {
            padding: 0;
            background: transparent;
        }
        .catatan-rendered blockquote {
            padding-left: 0.9rem;
            border-left: 2px solid #cbd5e1;
            color: #64748b;
        }
        html.dark .catatan-rendered blockquote {
            border-left-color: #334155;
            color: #94a3b8;
        }
        .catatan-rendered hr {
            margin: 1rem 0;
            border-color: #e5e7eb;
        }
        html.dark .catatan-rendered hr { border-color: #1e293b; }
        .catatan-table-scroll {
            max-width: 100%;
            overflow-x: auto;
            border: 1px solid #e2e8f0;
            border-radius: 0.65rem;
        }
        html.dark .catatan-table-scroll { border-color: #1e293b; }
        .catatan-table-scroll table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.875em;
        }
        .catatan-table-scroll :is(th, td) {
            padding: 0.5rem 0.75rem;
            text-align: left;
            border-bottom: 1px solid #e2e8f0;
            white-space: nowrap;
        }
        html.dark .catatan-table-scroll :is(th, td) { border-bottom-color: #1e293b; }
        .catatan-table-scroll th {
            font-weight: 700;
            background: #f8fafc;
        }
        html.dark .catatan-table-scroll th { background: rgba(30, 41, 59, 0.7); }
        .catatan-table-scroll tbody tr:last-child td { border-bottom: 0; }
        .catatan-rendered .ai-math { overflow-wrap: normal; }
        .catatan-rendered .ai-math:not(.ai-math-display) {
            display: inline;
            overflow-wrap: break-word;
        }
        .catatan-rendered .ai-math:not(.ai-math-display) .katex {
            white-space: normal;
        }
        .catatan-rendered .ai-math-display {
            display: block;
            max-width: 100%;
            overflow-x: auto;
            overflow-y: hidden;
            padding-block: 0.5rem;
            margin-block: 0.5rem;
        }
        .catatan-rendered .ai-math-display .katex-display {
            margin: 0;
            text-align: left;
        }
        .catatan-rendered .ai-math-display .katex-display > .katex { text-align: left; }
        .catatan-rendered .ai-math .katex { font-size: 1.06em; }
        /* Pecah kerja layout/paint browser khusus dokumen sangat panjang (> 60 blok) */
        .catatan-rendered.catatan-rendered-long > * {
            content-visibility: auto;
            contain-intrinsic-size: auto 48px;
        }
        .catatan-rendered .ai-math-error {
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            white-space: pre-wrap;
        }

        /* Adaptive directional FLIP (compositor-only, on-demand will-change) */
        .catatan-split-panel {
            transform-origin: 50% 50%;
            contain: layout style;
        }
        .catatan-split-panel.is-animating {
            will-change: transform, opacity;
            transition:
                transform 320ms cubic-bezier(0.22, 1, 0.36, 1),
                opacity 200ms ease-out;
        }
        .catatan-split-panel.is-closing {
            will-change: transform, opacity;
            transition:
                transform 210ms cubic-bezier(0.4, 0, 1, 1),
                opacity 160ms ease-in;
        }
        .catatan-split-rail.is-animating {
            will-change: transform, opacity;
            transition:
                transform 280ms cubic-bezier(0.22, 1, 0.36, 1) 45ms,
                opacity 220ms ease-out 45ms;
        }

        /* Mobile in-page rail switcher */
        @media (max-width: 1023px) {
            .catatan-split.is-rail-open [data-catatan-reader-panel] {
                display: none;
            }
            .catatan-split.is-rail-open [data-reader-rail] {
                display: flex;
                min-height: calc(100dvh - 135px);
            }
        }

        [data-reader-body]::-webkit-scrollbar,
        [data-rail-list-wrap]::-webkit-scrollbar {
            width: 6px;
        }
        [data-reader-body]::-webkit-scrollbar-track,
        [data-rail-list-wrap]::-webkit-scrollbar-track {
            background: transparent;
        }
        [data-reader-body]::-webkit-scrollbar-thumb,
        [data-rail-list-wrap]::-webkit-scrollbar-thumb {
            background-color: rgba(148, 163, 184, 0.35);
            border-radius: 9999px;
        }
        html.dark [data-reader-body]::-webkit-scrollbar-thumb,
        html.dark [data-rail-list-wrap]::-webkit-scrollbar-thumb {
            background-color: rgba(100, 116, 139, 0.45);
        }

        @media (prefers-reduced-motion: reduce) {
            .catatan-split-panel.is-animating,
            .catatan-split-panel.is-closing,
            .catatan-split-rail.is-animating {
                transition: none !important;
            }
        }
    </style>
@endpush

@push('scripts')
    <script>
        (() => {
            let cleanupActive = null;

            const initCatatanWorkspace = () => {
                if (cleanupActive) {
                    cleanupActive();
                    cleanupActive = null;
                }

                const root = document.querySelector('[data-catatan-workspace]');
                if (!root) return;

                const guestMode = root.dataset.guestMode === '1';
                const csrfToken = root.dataset.csrf || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                const railUrl = root.dataset.railUrl || '';
                const previewUrl = root.dataset.previewUrl || '';
                const storeUrl = root.dataset.storeUrl || '';
                const bulkTrashUrl = root.dataset.bulkTrashUrl || '';
                const bulkRestoreUrl = root.dataset.bulkRestoreUrl || '';
                const bulkForceDeleteUrl = root.dataset.bulkForceDeleteUrl || '';
                const todayStr = root.dataset.today || new Date().toISOString().slice(0, 10);

                // Header controls (berada di #app-header melalui section page_title/page_description/page_actions)
                const headerRoot = document.getElementById('app-header') || document;
                const wsHeading = headerRoot.querySelector('[data-ws-heading]');
                const wsSubtitle = headerRoot.querySelector('[data-ws-subtitle]');
                const btnManage = headerRoot.querySelector('[data-action-manage]');
                const manageLabel = headerRoot.querySelector('[data-manage-label]');
                const btnTrash = headerRoot.querySelector('[data-action-trash]');
                const trashLabel = headerRoot.querySelector('[data-trash-label]');
                const btnNew = headerRoot.querySelector('[data-action-new]');

                // Grid & Manage view
                const gridView = root.querySelector('[data-ws-grid-view]');
                const grid = root.querySelector('[data-catatan-grid]');
                const gridEmpty = root.querySelector('[data-grid-empty]');
                const gridEmptyText = root.querySelector('[data-grid-empty-text]');
                const gridLoading = root.querySelector('[data-grid-loading]');
                const ssrPagination = root.querySelector('[data-ssr-pagination]');
                const gridFilterMoreWrap = root.querySelector('[data-grid-filter-more-wrap]');
                const gridFilterMoreBtn = root.querySelector('[data-grid-filter-more]');

                const manageBar = root.querySelector('[data-manage-bar]');
                const manageSearchForm = root.querySelector('[data-manage-search-form]');
                const manageSearchInput = root.querySelector('[data-manage-search]');
                const manageFilterToggle = root.querySelector('[data-manage-filter-toggle]');
                const manageFilters = root.querySelector('[data-manage-filters]');
                const manageDateFrom = root.querySelector('[data-manage-date-from]');
                const manageDateTo = root.querySelector('[data-manage-date-to]');
                const manageSort = root.querySelector('[data-manage-sort]');
                const manageApply = root.querySelector('[data-manage-apply]');
                const manageReset = root.querySelector('[data-manage-reset]');
                const manageSelectAll = root.querySelector('[data-manage-select-all]');
                const manageSelectedCount = root.querySelector('[data-manage-selected-count]');
                const manageBulkTrash = root.querySelector('[data-manage-bulk-trash]');

                // Split view (in-page reader + editor + rail)
                const splitView = root.querySelector('[data-catatan-reader]');
                const panel = root.querySelector('[data-catatan-reader-panel]');
                const railAside = root.querySelector('[data-reader-rail]');
                const paneRead = root.querySelector('[data-pane-read]');
                const paneEditor = root.querySelector('[data-pane-editor]');

                const readerClose = root.querySelector('[data-reader-close]');
                const railToggleBtn = root.querySelector('[data-reader-rail-toggle]');
                const railCloseBtn = root.querySelector('[data-reader-rail-close]');
                const readerDate = root.querySelector('[data-reader-date]');
                const readerTitle = root.querySelector('[data-reader-title]');
                const readerMeta = root.querySelector('[data-reader-meta]');
                const readerLoading = root.querySelector('[data-reader-loading]');
                const readerError = root.querySelector('[data-reader-error]');
                const readerRetry = root.querySelector('[data-reader-retry]');
                const readerContent = root.querySelector('[data-reader-content]');
                const readerRaw = root.querySelector('[data-reader-raw]');
                const readerShowRaw = root.querySelector('[data-reader-show-raw]');
                const readerEditBtn = root.querySelector('[data-reader-edit]');
                const readerDeleteBtn = root.querySelector('[data-reader-delete]');

                // Editor elements
                const editorBackBtn = root.querySelector('[data-editor-back]');
                const editorCancelBtn = root.querySelector('[data-editor-cancel]');
                const editorDatePill = root.querySelector('[data-editor-date-pill]');
                const editorDateTrigger = root.querySelector('[data-editor-date-trigger]');
                const editorMetaDate = root.querySelector('[data-editor-meta-date]');
                const editorSaveBtn = root.querySelector('[data-editor-save]');
                const editorSaveLabel = root.querySelector('[data-editor-save-label]');
                const editorAlert = root.querySelector('[data-editor-alert]');
                const editorJudul = root.querySelector('[data-editor-judul]');
                const editorTanggal = root.querySelector('[data-editor-tanggal]');
                const editorShowPreview = root.querySelector('[data-editor-show-preview]');
                const editorShowRaw = root.querySelector('[data-editor-show-raw]');
                const editorPreview = root.querySelector('[data-editor-preview]');
                const editorIsi = root.querySelector('[data-editor-isi]');
                const editorErrJudul = root.querySelector('[data-editor-err-judul]');
                const editorErrTanggal = root.querySelector('[data-editor-err-tanggal]');
                const editorErrIsi = root.querySelector('[data-editor-err-isi]');

                // Rail elements
                const railNewBtn = root.querySelector('[data-rail-new]');
                const railListWrap = root.querySelector('[data-rail-list-wrap]');
                const railList = root.querySelector('[data-rail-list]');
                const railCount = root.querySelector('[data-rail-count]');
                const railSearchForm = root.querySelector('[data-rail-search-form]');
                const railSearchInput = root.querySelector('[data-rail-search-input]');
                const railSearchClear = root.querySelector('[data-rail-search-clear]');
                const railLoading = root.querySelector('[data-rail-loading]');
                const railError = root.querySelector('[data-rail-error]');
                const railErrorText = railError?.querySelector('p') || null;
                const railRetry = root.querySelector('[data-rail-retry]');
                const railEmpty = root.querySelector('[data-rail-empty]');
                const railLoadMore = root.querySelector('[data-rail-load-more]');
                const railCap = root.querySelector('[data-rail-cap]');
                const railEnd = root.querySelector('[data-rail-end]');
                const railSentinel = root.querySelector('[data-rail-sentinel]');

                // Trash elements
                const trashView = root.querySelector('[data-ws-trash-view]');
                const trashBackBtn = root.querySelector('[data-trash-back]');
                const trashSelectAll = root.querySelector('[data-trash-select-all]');
                const trashSelectedCount = root.querySelector('[data-trash-selected-count]');
                const trashBulkRestore = root.querySelector('[data-trash-bulk-restore]');
                const trashBulkDelete = root.querySelector('[data-trash-bulk-delete]');
                const trashLoading = root.querySelector('[data-trash-loading]');
                const trashEmpty = root.querySelector('[data-trash-empty]');
                const trashList = root.querySelector('[data-trash-list]');
                const trashMoreWrap = root.querySelector('[data-trash-more-wrap]');
                const trashMoreBtn = root.querySelector('[data-trash-more]');

                const toastEl = root.querySelector('[data-ws-toast]');

                if (!gridView || !grid || !splitView || !panel) return;

                const MAX_CONTENT_CACHE = 40;
                const MAX_RAIL_ITEMS = 300;
                const ACTIVE_RAIL_CLS = 'flex w-full items-center gap-3 rounded-xl px-3.5 py-2.5 text-left transition bg-indigo-600 text-white shadow-sm dark:bg-indigo-500';
                const INACTIVE_RAIL_CLS = 'flex w-full items-center gap-3 rounded-xl px-3.5 py-2.5 text-left transition text-slate-600 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-300 dark:hover:bg-slate-800/70 dark:hover:text-white';

                const makeSvg = (paths, cls = 'h-4 w-4 shrink-0', strokeWidth = '1.6') => {
                    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
                    svg.setAttribute('viewBox', '0 0 24 24');
                    svg.setAttribute('fill', 'none');
                    svg.setAttribute('stroke', 'currentColor');
                    svg.setAttribute('stroke-width', strokeWidth);
                    svg.setAttribute('class', cls);
                    for (const d of paths) {
                        const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
                        path.setAttribute('stroke-linecap', 'round');
                        path.setAttribute('stroke-linejoin', 'round');
                        path.setAttribute('d', d);
                        svg.appendChild(path);
                    }
                    return svg;
                };

                const docIconTemplate = makeSvg(
                    ['M19.5 14.25v-2.625a3.375 3.375 0 00-3.375-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z'],
                    'h-4 w-4 shrink-0 opacity-90'
                );
                const expandIconTemplate = makeSvg(
                    ['M3.75 3.75v4.5m0-4.5h4.5m-4.5 0L9 9M3.75 20.25v-4.5m0 4.5h4.5m-4.5 0L9 15M20.25 3.75h-4.5m4.5 0v4.5m0-4.5L15 9m5.25 11.25h-4.5m4.5 0v-4.5m0 4.5L15 15'],
                    'h-4 w-4'
                );
                const editIconTemplate = makeSvg(
                    ['M15.232 5.232l3.536 3.536m-2.036-5.036l-9.193 9.193a2 2 0 00-.512.878l-.708 2.829 2.829-.707a2 2 0 00.878-.512l9.193-9.193a1.5 1.5 0 000-2.121z'],
                    'h-4 w-4 shrink-0',
                    '1.5'
                );

                const prefersReducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                const clamp = (value, min, max) => Math.max(min, Math.min(max, value));
                const isSafeUrl = (url) => typeof url === 'string' && url !== '' && (url.startsWith('/') || url.startsWith(window.location.origin));

                // Bounded LRU cache for full decrypted bodies
                const noteContentCache = new Map();
                const cacheGet = (key) => {
                    const id = Number(key);
                    if (!noteContentCache.has(id)) return undefined;
                    const val = noteContentCache.get(id);
                    noteContentCache.delete(id);
                    noteContentCache.set(id, val);
                    return val;
                };
                const cacheSet = (key, val) => {
                    const id = Number(key);
                    if (noteContentCache.has(id)) noteContentCache.delete(id);
                    noteContentCache.set(id, val);
                    if (noteContentCache.size > MAX_CONTENT_CACHE) {
                        const oldestKey = noteContentCache.keys().next().value;
                        noteContentCache.delete(oldestKey);
                    }
                };
                const cacheDelete = (key) => noteContentCache.delete(Number(key));

                const state = {
                    view: 'grid', // 'grid' | 'split' | 'trash'
                    subMode: 'read', // 'read' | 'create' | 'edit'
                    managing: false,
                    isAnimating: false,
                    trashCount: Number(root.dataset.trashCount || 0),
                    activeId: null,
                    activeItem: null,
                    activeRailBtn: null,
                    activeCardId: null,
                    lastDirection: 'from-center',
                    lastTriggerId: null,
                    editorDirty: false,
                    editorLoading: false,
                    editorSaving: false,
                    editorReturnToRead: false,
                    editorEditingRaw: false,
                    editorRenderedSource: null,
                    editorRenderedHtml: null,
                    previewAbort: null,
                    pasteTimer: null,
                    skipNextBlurRender: false,
                    selectedIds: new Set(),
                    trashSelectedIds: new Set(),
                    // Filter state for manage mode
                    filterActive: false,
                    filterQuery: '',
                    filterDateFrom: '',
                    filterDateTo: '',
                    filterSort: 'latest',
                    filterNextPage: null,
                    // Trash state
                    trashLoaded: false,
                    trashNextPage: null,
                    trashAbort: null,
                    // Rail state
                    railInitialized: false,
                    railQuery: '',
                    railNextCursor: null,
                    railHasMore: false,
                    railCapped: false,
                    railLoading: false,
                    railItemMap: new Map(),
                    railBtnMap: new Map(),
                    railAbort: null,
                    contentAbort: null,
                    gridAbort: null,
                    searchTimer: null,
                    manageSearchTimer: null,
                    openTimer: null,
                    closeTimer: null,
                    toastTimer: null,
                    observer: null,
                };

                const showToast = (message, tone = 'success') => {
                    if (!toastEl) return;
                    clearTimeout(state.toastTimer);
                    toastEl.textContent = message;
                    toastEl.className = 'fixed bottom-5 left-1/2 z-40 flex -translate-x-1/2 items-center gap-2 rounded-xl border px-4 py-2.5 text-xs font-semibold shadow-lg transition-opacity duration-200 ' +
                        (tone === 'error'
                            ? 'border-rose-200 bg-rose-600 text-white'
                            : 'border-emerald-200/30 bg-slate-900 text-white dark:border-slate-700 dark:bg-slate-800');
                    requestAnimationFrame(() => toastEl.classList.add('opacity-100'));
                    state.toastTimer = window.setTimeout(() => {
                        toastEl.classList.remove('opacity-100');
                        toastEl.classList.add('opacity-0');
                        window.setTimeout(() => toastEl.classList.add('hidden'), 200);
                    }, 3000);
                };

                const updateTrashCount = (next) => {
                    if (!Number.isFinite(Number(next))) return;
                    state.trashCount = Math.max(0, Number(next));
                    if (trashLabel) trashLabel.textContent = `Sampah (${state.trashCount})`;
                };

                const setHeaderMeta = () => {
                    if (!wsHeading || !wsSubtitle) return;
                    if (state.view === 'trash') {
                        wsHeading.textContent = 'Sampah Catatan';
                        wsSubtitle.textContent = 'Pulihkan catatan atau hapus permanen dari sini';
                    } else if (state.view === 'split') {
                        wsHeading.textContent = 'Catatan Pribadi';
                        wsSubtitle.textContent = state.subMode === 'create'
                            ? 'Tulis catatan baru'
                            : state.subMode === 'edit'
                                ? 'Perbarui isi catatan'
                                : 'Baca, edit, atau berpindah catatan langsung';
                    } else if (state.managing) {
                        wsHeading.textContent = 'Kelola Catatan';
                        wsSubtitle.textContent = 'Cari, filter, lalu pilih catatan yang ingin dirapikan';
                    } else {
                        wsHeading.textContent = 'Catatan Pribadi';
                        wsSubtitle.textContent = 'Simpan ide, ringkasan, atau hal penting lainnya';
                    }
                    if (manageLabel) manageLabel.textContent = state.managing ? 'Selesai' : 'Kelola';
                    btnManage?.setAttribute('aria-pressed', state.managing ? 'true' : 'false');
                    btnTrash?.setAttribute('aria-pressed', state.view === 'trash' ? 'true' : 'false');
                };

                const jsonHeaders = () => ({
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrfToken,
                });

                const getCards = () => [...grid.querySelectorAll('[data-catatan-card]')];
                const findCardById = (id) => grid.querySelector(`[data-catatan-card][data-catatan-id="${Number(id)}"]`);

                const cardToItem = (card) => ({
                    id: Number(card.dataset.catatanId),
                    judul: card.dataset.catatanTitle || '',
                    tanggal: card.dataset.catatanTanggal || todayStr,
                    tanggal_label: card.dataset.catatanDate || '',
                    preview_isi: card.dataset.catatanPreview || '',
                    show_preview: card.dataset.catatanShowPreview === '1',
                    show_url: card.dataset.catatanUrl || '',
                    edit_url: card.dataset.catatanEditUrl || '',
                    destroy_url: card.dataset.catatanDestroyUrl || '',
                });

                const syncGridEmptyState = (customText = '') => {
                    const count = getCards().length;
                    grid.classList.toggle('hidden', count === 0);
                    gridEmpty?.classList.toggle('hidden', count > 0);
                    if (gridEmptyText && customText) {
                        gridEmptyText.textContent = customText;
                    } else if (gridEmptyText && count === 0) {
                        gridEmptyText.textContent = state.filterActive
                            ? 'Tidak ada catatan yang cocok dengan filter.'
                            : 'Belum ada catatan. Klik + Catatan Baru untuk mulai menulis.';
                    }
                };

                const buildCardElement = (item) => {
                    const previewText = (item.preview_isi || '').trim() !== '' ? item.preview_isi : 'Preview disembunyikan';
                    const article = document.createElement('article');
                    article.dataset.catatanCard = '';
                    article.tabIndex = 0;
                    article.dataset.catatanId = String(item.id);
                    article.dataset.catatanTitle = item.judul || '';
                    article.dataset.catatanTanggal = item.tanggal || todayStr;
                    article.dataset.catatanDate = item.tanggal_label || '-';
                    article.dataset.catatanPreview = previewText;
                    article.dataset.catatanShowPreview = item.show_preview ? '1' : '0';
                    article.dataset.catatanUrl = item.show_url || '';
                    article.dataset.catatanEditUrl = item.edit_url || '';
                    article.dataset.catatanDestroyUrl = item.destroy_url || '';
                    article.className = 'group flex h-full min-w-0 cursor-pointer flex-col rounded-2xl border border-gray-100 bg-white p-4 sm:p-5 shadow-sm transition hover:border-indigo-200 hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-indigo-300 dark:border-slate-800 dark:bg-slate-900/90 dark:hover:border-indigo-500/40' +
                        (state.selectedIds.has(Number(item.id)) ? ' is-selected' : '');

                    const top = document.createElement('div');
                    top.className = 'flex items-center justify-between gap-3 text-xs text-gray-500';

                    const topLeft = document.createElement('div');
                    topLeft.className = 'flex min-w-0 items-center gap-2.5';

                    const cb = document.createElement('input');
                    cb.type = 'checkbox';
                    cb.dataset.cardCheckbox = '';
                    cb.value = String(item.id);
                    cb.checked = state.selectedIds.has(Number(item.id));
                    cb.setAttribute('aria-label', `Pilih catatan ${item.judul || ''}`);
                    cb.className = 'manage-only hidden h-4 w-4 shrink-0 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-slate-600 dark:bg-slate-900';

                    const datePill = document.createElement('span');
                    datePill.className = 'inline-flex shrink-0 items-center whitespace-nowrap rounded-full bg-indigo-50 px-3 py-1 font-semibold text-indigo-600 dark:border dark:border-indigo-500/20 dark:bg-indigo-500/15 dark:text-indigo-200';
                    datePill.textContent = item.tanggal_label || '-';

                    topLeft.appendChild(cb);
                    topLeft.appendChild(datePill);

                    const expandBtn = document.createElement('button');
                    expandBtn.type = 'button';
                    expandBtn.dataset.catatanToggle = '';
                    expandBtn.setAttribute('aria-label', `Buka catatan ${item.judul || ''}`);
                    expandBtn.className = 'manage-hide inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-indigo-100 bg-indigo-50 text-indigo-600 transition hover:border-indigo-200 hover:bg-indigo-100/70 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-indigo-300 dark:border-indigo-500/25 dark:bg-indigo-500/10 dark:text-indigo-200 dark:hover:border-indigo-400/50 dark:hover:bg-indigo-500/20';
                    expandBtn.appendChild(expandIconTemplate.cloneNode(true));

                    top.appendChild(topLeft);
                    top.appendChild(expandBtn);

                    const h3 = document.createElement('h3');
                    h3.className = 'mt-4 text-base sm:text-lg font-semibold text-gray-900 line-clamp-2 break-words catatan-title dark:text-slate-100';
                    h3.textContent = item.judul || '(Tanpa judul)';

                    const bodyWrap = document.createElement('div');
                    bodyWrap.className = 'mt-2 mb-4 flex-1 text-sm text-gray-600 dark:text-slate-400';
                    const p = document.createElement('p');
                    p.className = 'line-clamp-3 break-words catatan-preview';
                    p.textContent = previewText;
                    bodyWrap.appendChild(p);

                    article.appendChild(top);
                    article.appendChild(h3);
                    article.appendChild(bodyWrap);

                    if (!guestMode) {
                        const footer = document.createElement('div');
                        footer.className = 'mt-auto flex items-center justify-between gap-3 border-t border-gray-100 pt-3 text-sm dark:border-slate-800';

                        const editBtn = document.createElement('button');
                        editBtn.type = 'button';
                        editBtn.dataset.cardEdit = '';
                        editBtn.className = 'inline-flex min-h-[34px] items-center gap-1.5 font-semibold text-indigo-600 transition hover:text-indigo-800 dark:text-indigo-300 dark:hover:text-indigo-200';
                        editBtn.appendChild(editIconTemplate.cloneNode(true));
                        editBtn.appendChild(document.createTextNode('Edit'));

                        const delBtn = document.createElement('button');
                        delBtn.type = 'button';
                        delBtn.dataset.cardDelete = '';
                        delBtn.className = 'inline-flex min-h-[34px] items-center font-semibold text-rose-600 transition hover:text-rose-700 dark:text-rose-400 dark:hover:text-rose-300';
                        delBtn.textContent = 'Hapus';

                        footer.appendChild(editBtn);
                        footer.appendChild(delBtn);
                        article.appendChild(footer);
                    }

                    return article;
                };

                const upsertGridCard = (item) => {
                    const existing = findCardById(item.id);
                    const nextCard = buildCardElement(item);
                    if (existing) {
                        existing.replaceWith(nextCard);
                    } else {
                        grid.prepend(nextCard);
                    }
                    syncGridEmptyState();
                };

                const removeGridCard = (id) => {
                    findCardById(id)?.remove();
                    state.selectedIds.delete(Number(id));
                    syncManageSelectionUI();
                    syncGridEmptyState();
                };

                // Detect adaptive direction based on card column position inside grid
                const detectExpandDirection = (card) => {
                    if (!card) return 'from-center';
                    const colTemplate = window.getComputedStyle(grid).gridTemplateColumns.trim();
                    const colCount = colTemplate && colTemplate !== 'none' ? colTemplate.split(/\s+/).length : 1;
                    if (colCount <= 1) return 'from-center';

                    const gridRect = grid.getBoundingClientRect();
                    const cardRect = card.getBoundingClientRect();
                    const gridCenterX = gridRect.left + gridRect.width / 2;
                    const cardCenterX = cardRect.left + cardRect.width / 2;
                    const ratio = (cardCenterX - gridCenterX) / Math.max(1, gridRect.width / 2);

                    if (ratio < -0.25) return 'from-left';
                    if (ratio > 0.25) return 'from-right';
                    return 'from-center';
                };

                const computeFlipTransform = (sourceRect, targetRect, direction) => {
                    if (!sourceRect || !targetRect.width || !targetRect.height) {
                        return { origin: '50% 50%', transform: 'translate3d(0, 12px, 0) scale(0.96)' };
                    }
                    const sx = clamp(sourceRect.width / targetRect.width, 0.28, 0.92);
                    const sy = clamp(sourceRect.height / targetRect.height, 0.24, 0.92);
                    const dy = (sourceRect.top + sourceRect.height / 2) - (targetRect.top + targetRect.height / 2);

                    if (direction === 'from-left') {
                        return {
                            origin: '0% 50%',
                            transform: `translate3d(${(sourceRect.left - targetRect.left).toFixed(1)}px, ${dy.toFixed(1)}px, 0) scale(${sx.toFixed(3)}, ${sy.toFixed(3)})`,
                        };
                    }
                    if (direction === 'from-right') {
                        return {
                            origin: '100% 50%',
                            transform: `translate3d(${(sourceRect.right - targetRect.right).toFixed(1)}px, ${dy.toFixed(1)}px, 0) scale(${sx.toFixed(3)}, ${sy.toFixed(3)})`,
                        };
                    }
                    return {
                        origin: '50% 50%',
                        transform: `translate3d(${((sourceRect.left + sourceRect.width / 2) - (targetRect.left + targetRect.width / 2)).toFixed(1)}px, ${dy.toFixed(1)}px, 0) scale(${sx.toFixed(3)}, ${sy.toFixed(3)})`,
                    };
                };

                const setMobileRailOpen = (open) => {
                    splitView.classList.toggle('is-rail-open', open);
                    railToggleBtn?.setAttribute('aria-expanded', open ? 'true' : 'false');
                    if (open) {
                        window.setTimeout(() => railSearchInput?.focus({ preventScroll: true }), 40);
                    }
                };

                const confirmLeaveDirtyEditor = () => {
                    if (state.view === 'split' && (state.subMode === 'create' || state.subMode === 'edit') && state.editorDirty) {
                        return window.confirm('Ada perubahan yang belum disimpan. Yakin ingin meninggalkan editor?');
                    }
                    return true;
                };

                const switchSubMode = (mode) => {
                    state.subMode = mode;
                    const editing = mode === 'create' || mode === 'edit';
                    paneRead?.classList.toggle('hidden', editing);
                    paneEditor?.classList.toggle('hidden', !editing);
                    paneEditor?.classList.toggle('flex', editing);
                    setHeaderMeta();
                };

                const clearEditorErrors = () => {
                    editorAlert?.classList.add('hidden');
                    if (editorAlert) editorAlert.textContent = '';
                    [editorErrJudul, editorErrTanggal, editorErrIsi].forEach((el) => {
                        if (!el) return;
                        el.classList.add('hidden');
                        el.textContent = '';
                    });
                };

                const populateReader = (item) => {
                    readerDate.textContent = item.tanggal_label || '-';
                    readerTitle.textContent = item.judul || '(Tanpa judul)';
                    readerMeta.textContent = item.tanggal_label ? `Tanggal catatan · ${item.tanggal_label}` : '';
                };

                const highlightActiveRailItem = () => {
                    if (state.activeRailBtn) {
                        state.activeRailBtn.setAttribute('aria-current', 'false');
                        state.activeRailBtn.className = INACTIVE_RAIL_CLS;
                        state.activeRailBtn = null;
                    }
                    const nextBtn = state.railBtnMap.get(Number(state.activeId)) || null;
                    if (nextBtn) {
                        nextBtn.setAttribute('aria-current', 'true');
                        nextBtn.className = ACTIVE_RAIL_CLS;
                        state.activeRailBtn = nextBtn;
                    }
                };

                const createRailItemElement = (item) => {
                    const numericId = Number(item.id);
                    const isActive = numericId === Number(state.activeId);
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.dataset.railItem = '1';
                    btn.dataset.railItemId = String(numericId);
                    btn.setAttribute('aria-current', isActive ? 'true' : 'false');
                    btn.className = isActive ? ACTIVE_RAIL_CLS : INACTIVE_RAIL_CLS;

                    const textWrap = document.createElement('span');
                    textWrap.className = 'min-w-0 flex-1';

                    const titleEl = document.createElement('span');
                    titleEl.className = 'block truncate text-sm font-semibold leading-tight';
                    titleEl.textContent = item.judul || '(Tanpa judul)';

                    const dateEl = document.createElement('span');
                    dateEl.className = 'mt-0.5 block truncate text-[11px] opacity-80';
                    dateEl.textContent = item.tanggal_label || '-';

                    textWrap.appendChild(titleEl);
                    textWrap.appendChild(dateEl);
                    btn.appendChild(docIconTemplate.cloneNode(true));
                    btn.appendChild(textWrap);
                    return btn;
                };

                const syncRailFooter = (hasError = false, errorMessage = '') => {
                    const count = state.railItemMap.size;
                    if (railCount) {
                        if (state.railLoading && count === 0) {
                            railCount.textContent = 'Memuat daftar...';
                        } else if (state.railQuery) {
                            railCount.textContent = `${count}${state.railHasMore && !state.railCapped ? '+' : ''} hasil dimuat`;
                        } else {
                            railCount.textContent = `${count}${state.railHasMore && !state.railCapped ? '+' : ''} catatan dimuat`;
                        }
                    }
                    if (railErrorText) {
                        railErrorText.textContent = errorMessage || 'Gagal memuat daftar catatan.';
                    }
                    railLoading?.classList.toggle('hidden', !state.railLoading);
                    railLoading?.classList.toggle('flex', state.railLoading);
                    railError?.classList.toggle('hidden', !hasError);
                    railEmpty?.classList.toggle('hidden', state.railLoading || hasError || count > 0);
                    railLoadMore?.classList.toggle('hidden', state.railLoading || hasError || !state.railHasMore || state.railCapped);
                    railCap?.classList.toggle('hidden', state.railLoading || hasError || !state.railCapped);
                    railEnd?.classList.toggle('hidden', state.railLoading || hasError || state.railHasMore || state.railCapped || count === 0);
                };

                const renderRailItems = (items, { append = false } = {}) => {
                    if (!railList) return;
                    if (!append) {
                        railList.textContent = '';
                        state.railItemMap.clear();
                        state.railBtnMap.clear();
                        state.activeRailBtn = null;
                        state.railCapped = false;
                    }
                    const fragment = document.createDocumentFragment();
                    for (const item of items) {
                        if (state.railItemMap.size >= MAX_RAIL_ITEMS) {
                            state.railCapped = true;
                            break;
                        }
                        const numericId = Number(item.id);
                        if (state.railItemMap.has(numericId)) continue;
                        const btn = createRailItemElement(item);
                        state.railItemMap.set(numericId, item);
                        state.railBtnMap.set(numericId, btn);
                        fragment.appendChild(btn);
                    }
                    railList.appendChild(fragment);
                    highlightActiveRailItem();
                };

                const upsertRailItem = (item) => {
                    if (!railList) return;
                    const numericId = Number(item.id);
                    const nextBtn = createRailItemElement(item);
                    const existingBtn = state.railBtnMap.get(numericId);
                    state.railItemMap.set(numericId, item);
                    state.railBtnMap.set(numericId, nextBtn);
                    if (existingBtn) {
                        existingBtn.replaceWith(nextBtn);
                    } else if (!state.railQuery) {
                        railList.prepend(nextBtn);
                    }
                    highlightActiveRailItem();
                    syncRailFooter(false);
                };

                const removeRailItem = (id) => {
                    const numericId = Number(id);
                    const btn = state.railBtnMap.get(numericId);
                    if (btn) btn.remove();
                    if (state.activeRailBtn === btn) state.activeRailBtn = null;
                    state.railBtnMap.delete(numericId);
                    state.railItemMap.delete(numericId);
                    syncRailFooter(false);
                };

                const loadGuestRail = (query) => {
                    const q = query.trim().toLowerCase();
                    const filtered = getCards().map(cardToItem).filter((item) => {
                        if (!q) return true;
                        return item.judul.toLowerCase().includes(q) || item.preview_isi.toLowerCase().includes(q);
                    });
                    state.railHasMore = false;
                    state.railNextCursor = null;
                    state.railCapped = false;
                    state.railLoading = false;
                    renderRailItems(filtered, { append: false });
                    syncRailFooter(false);
                };

                const fetchRailPage = async ({ cursor = null, append = false } = {}) => {
                    if (guestMode || !railUrl) {
                        loadGuestRail(state.railQuery);
                        return;
                    }
                    if (append && (state.railLoading || !state.railHasMore || state.railCapped)) return;

                    state.railAbort?.abort();
                    const controller = new AbortController();
                    state.railAbort = controller;
                    state.railLoading = true;
                    syncRailFooter(false);

                    try {
                        const url = new URL(railUrl, window.location.origin);
                        if (cursor && cursor.tanggal && cursor.id) {
                            url.searchParams.set('cursor_tanggal', cursor.tanggal);
                            url.searchParams.set('cursor_id', String(cursor.id));
                        }
                        if (state.railQuery) {
                            url.searchParams.set('q', state.railQuery);
                        }

                        const response = await fetch(url.toString(), {
                            signal: controller.signal,
                            headers: {
                                'Accept': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                        });

                        if (response.status === 429) {
                            state.railLoading = false;
                            syncRailFooter(true, 'Terlalu cepat — tunggu sebentar lalu coba lagi.');
                            return;
                        }
                        if (!response.ok) throw new Error('rail_failed');

                        const payload = await response.json();
                        if (controller.signal.aborted) return;

                        const items = Array.isArray(payload?.data) ? payload.data : [];
                        state.railNextCursor = payload?.meta?.next_cursor || null;
                        state.railHasMore = Boolean(payload?.meta?.has_more && state.railNextCursor);
                        state.railInitialized = true;
                        renderRailItems(items, { append });
                        if (state.railCapped) state.railHasMore = false;
                        state.railLoading = false;
                        syncRailFooter(false);
                    } catch (error) {
                        if (error?.name === 'AbortError') return;
                        state.railLoading = false;
                        syncRailFooter(true);
                    }
                };

                const cancelMathRender = (container) => {
                    if (!container || typeof window.polylifeCancelMath !== 'function') return;
                    window.polylifeCancelMath(container);
                };

                const abortEditorPreview = () => {
                    window.clearTimeout(state.pasteTimer);
                    state.pasteTimer = null;
                    state.previewAbort?.abort();
                    state.previewAbort = null;
                };

                const LONG_DOC_BLOCK_THRESHOLD = 60;
                const syncLongDocHint = (container) => {
                    if (!container) return;
                    container.classList.toggle('catatan-rendered-long', container.children.length > LONG_DOC_BLOCK_THRESHOLD);
                };

                const triggerMathRender = (container) => {
                    if (!container) return;
                    syncLongDocHint(container);
                    if (typeof window.polylifeRenderMath !== 'function') return;
                    if (!container.querySelector('[data-ai-math]:not([data-math-rendered])')) return;
                    window.polylifeRenderMath(container);
                };

                const applyRenderedOrPlain = (container, rawText, renderedHtml) => {
                    if (!container) return;
                    const html = String(renderedHtml ?? '');
                    if (html.trim() !== '') {
                        container.classList.remove('whitespace-pre-wrap');
                        container.innerHTML = html;
                        syncLongDocHint(container);
                    } else {
                        container.classList.remove('catatan-rendered-long');
                        container.classList.add('whitespace-pre-wrap');
                        container.textContent = rawText;
                    }
                };

                const syncReaderRawMode = () => {
                    const showRaw = Boolean(readerShowRaw?.checked);
                    readerRaw?.classList.toggle('hidden', !showRaw);
                    readerContent?.classList.toggle('hidden', showRaw);
                    if (showRaw) {
                        cancelMathRender(readerContent);
                    } else {
                        triggerMathRender(readerContent);
                    }
                };

                const applyReaderBody = (rawText, renderedHtml = '') => {
                    const text = String(rawText ?? '');
                    const isEmpty = text.trim() === '';
                    cancelMathRender(readerContent);
                    if (readerRaw) {
                        readerRaw.textContent = isEmpty ? '(Tanpa isi)' : text;
                    }
                    if (readerContent) {
                        if (isEmpty) {
                            readerContent.classList.remove('catatan-rendered-long');
                            readerContent.classList.add('whitespace-pre-wrap');
                            readerContent.textContent = '(Tanpa isi)';
                        } else {
                            applyRenderedOrPlain(readerContent, text, renderedHtml);
                        }
                    }
                    syncReaderRawMode();
                };

                const syncEditorRawMode = async ({ focusTextarea = false } = {}) => {
                    const showTextarea = Boolean(editorShowRaw?.checked) || state.editorEditingRaw;
                    if (showTextarea) {
                        abortEditorPreview();
                        cancelMathRender(editorPreview);
                        editorPreview?.classList.add('hidden');
                        editorIsi?.classList.remove('hidden');
                        resizeEditorTextarea();
                        if (focusTextarea) editorIsi?.focus({ preventScroll: true });
                        return;
                    }

                    const raw = editorIsi?.value || '';
                    editorIsi?.classList.add('hidden');
                    editorPreview?.classList.remove('hidden');
                    if (!editorPreview) return;

                    if (raw.trim() === '') {
                        abortEditorPreview();
                        cancelMathRender(editorPreview);
                        editorPreview.classList.remove('catatan-rendered-long', 'whitespace-pre-wrap');
                        editorPreview.innerHTML = '<span class="text-gray-300 dark:text-slate-600">Mulai menulis di sini...</span>';
                        return;
                    }

                    if (state.editorRenderedSource === raw && state.editorRenderedHtml !== null) {
                        abortEditorPreview();
                        cancelMathRender(editorPreview);
                        applyRenderedOrPlain(editorPreview, raw, state.editorRenderedHtml);
                        triggerMathRender(editorPreview);
                        return;
                    }

                    if (!isSafeUrl(previewUrl)) {
                        abortEditorPreview();
                        cancelMathRender(editorPreview);
                        applyRenderedOrPlain(editorPreview, raw, '');
                        return;
                    }

                    abortEditorPreview();
                    cancelMathRender(editorPreview);
                    const controller = new AbortController();
                    state.previewAbort = controller;
                    editorPreview.classList.remove('catatan-rendered-long', 'whitespace-pre-wrap');
                    editorPreview.innerHTML = '<span class="text-xs text-gray-400 dark:text-slate-500">Merender preview...</span>';

                    try {
                        const response = await fetch(previewUrl, {
                            method: 'POST',
                            signal: controller.signal,
                            headers: {
                                ...jsonHeaders(),
                                'Content-Type': 'application/json',
                            },
                            body: JSON.stringify({ isi: raw }),
                        });
                        if (!response.ok) throw new Error('preview_failed');
                        const result = await response.json();
                        if (
                            controller.signal.aborted
                            || state.previewAbort !== controller
                            || (state.subMode !== 'create' && state.subMode !== 'edit')
                            || editorShowRaw?.checked
                            || state.editorEditingRaw
                            || (editorIsi?.value || '') !== raw
                        ) return;
                        const html = String(result?.html ?? '');
                        state.editorRenderedSource = raw;
                        state.editorRenderedHtml = html;
                        cancelMathRender(editorPreview);
                        applyRenderedOrPlain(editorPreview, raw, html);
                        triggerMathRender(editorPreview);
                    } catch (error) {
                        if (error?.name === 'AbortError') return;
                        if (
                            editorPreview
                            && state.previewAbort === controller
                            && (state.subMode === 'create' || state.subMode === 'edit')
                            && !editorShowRaw?.checked
                            && !state.editorEditingRaw
                            && (editorIsi?.value || '') === raw
                        ) {
                            cancelMathRender(editorPreview);
                            applyRenderedOrPlain(editorPreview, raw, '');
                        }
                    }
                };

                const fetchFullNote = async (item) => {
                    if (guestMode || !isSafeUrl(item.show_url)) {
                        return {
                            id: item.id,
                            judul: item.judul,
                            isi: item.preview_isi || '(Tanpa isi)',
                            rendered_html: '',
                            tanggal: item.tanggal || todayStr,
                            show_preview: Boolean(item.show_preview),
                        };
                    }

                    const cached = cacheGet(item.id);
                    if (cached !== undefined) return cached;

                    const controller = new AbortController();
                    state.contentAbort?.abort();
                    state.contentAbort = controller;

                    const response = await fetch(item.show_url, {
                        signal: controller.signal,
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });
                    if (!response.ok) throw new Error('note_load_failed');
                    const payload = await response.json();
                    if (controller.signal.aborted) {
                        const abortErr = new Error('aborted');
                        abortErr.name = 'AbortError';
                        throw abortErr;
                    }
                    const noteData = {
                        id: Number(payload?.data?.id ?? item.id),
                        judul: String(payload?.data?.judul ?? item.judul ?? ''),
                        isi: String(payload?.data?.isi ?? ''),
                        rendered_html: String(payload?.data?.rendered_html ?? ''),
                        tanggal: String(payload?.data?.tanggal ?? item.tanggal ?? todayStr),
                        show_preview: Boolean(payload?.data?.show_preview),
                    };
                    cacheSet(noteData.id, noteData);
                    return noteData;
                };

                const loadNoteContent = async (item) => {
                    state.contentAbort?.abort();
                    const cached = !guestMode ? cacheGet(item.id) : undefined;
                    if (cached !== undefined) {
                        readerLoading?.classList.add('hidden');
                        readerError?.classList.add('hidden');
                        readerTitle.textContent = cached.judul || item.judul || '(Tanpa judul)';
                        applyReaderBody(cached.isi, cached.rendered_html || '');
                        state.activeItem = { ...item, ...cached };
                        return;
                    }

                    if (guestMode || !isSafeUrl(item.show_url)) {
                        readerLoading?.classList.add('hidden');
                        readerError?.classList.add('hidden');
                        applyReaderBody(item.preview_isi || '', '');
                        return;
                    }

                    cancelMathRender(readerContent);
                    if (readerContent) readerContent.textContent = '';
                    if (readerRaw) readerRaw.textContent = '';
                    readerError?.classList.add('hidden');
                    readerLoading?.classList.remove('hidden');

                    try {
                        const noteData = await fetchFullNote(item);
                        if (Number(state.activeId) !== Number(item.id)) return;
                        state.activeItem = { ...item, ...noteData };
                        readerTitle.textContent = noteData.judul || '(Tanpa judul)';
                        readerLoading?.classList.add('hidden');
                        applyReaderBody(noteData.isi, noteData.rendered_html || '');
                    } catch (error) {
                        if (error?.name === 'AbortError') return;
                        readerLoading?.classList.add('hidden');
                        readerError?.classList.remove('hidden');
                    }
                };

                const clearSplitAnimationClasses = () => {
                    panel.classList.remove('is-animating', 'is-closing');
                    railAside?.classList.remove('is-animating');
                    panel.style.transform = '';
                    panel.style.opacity = '';
                    if (railAside) {
                        railAside.style.transform = '';
                        railAside.style.opacity = '';
                    }
                };

                const showSplitInPage = ({ card = null, direction = 'from-center', afterEnter = null }) => {
                    clearTimeout(state.openTimer);
                    clearTimeout(state.closeTimer);

                    const sourceRect = card ? card.getBoundingClientRect() : null;
                    state.lastDirection = direction;
                    state.activeCardId = card ? Number(card.dataset.catatanId) : null;
                    state.lastTriggerId = state.activeCardId;
                    state.view = 'split';

                    setMobileRailOpen(false);
                    trashView?.classList.add('hidden');
                    gridView.classList.add('hidden');
                    splitView.dataset.expandDirection = direction;
                    splitView.classList.remove('hidden');
                    setHeaderMeta();

                    clearSplitAnimationClasses();
                    if (prefersReducedMotion()) {
                        afterEnter?.();
                        return;
                    }

                    const targetRect = panel.getBoundingClientRect();
                    const flip = computeFlipTransform(sourceRect, targetRect, direction);
                    panel.style.transformOrigin = flip.origin;
                    panel.style.transform = flip.transform;
                    panel.style.opacity = '0.25';
                    if (railAside) {
                        railAside.style.transform = 'translate3d(14px, 0, 0)';
                        railAside.style.opacity = '0';
                    }

                    // Double-rAF commits initial transform without forced reflow
                    requestAnimationFrame(() => {
                        if (state.view !== 'split') return;
                        requestAnimationFrame(() => {
                            if (state.view !== 'split') return;
                            panel.classList.add('is-animating');
                            railAside?.classList.add('is-animating');
                            panel.style.transform = 'translate3d(0, 0, 0) scale(1, 1)';
                            panel.style.opacity = '1';
                            if (railAside) {
                                railAside.style.transform = 'translate3d(0, 0, 0)';
                                railAside.style.opacity = '1';
                            }

                            requestAnimationFrame(() => {
                                if (state.view !== 'split') return;
                                afterEnter?.();
                            });

                            const cleanup = () => {
                                clearTimeout(state.openTimer);
                                state.openTimer = null;
                                panel.removeEventListener('transitionend', onEnd);
                                if (state.view === 'split') clearSplitAnimationClasses();
                            };
                            const onEnd = (event) => {
                                if (event.target === panel && event.propertyName === 'transform') cleanup();
                            };
                            panel.addEventListener('transitionend', onEnd);
                            state.openTimer = window.setTimeout(cleanup, 380);
                        });
                    });
                };

                const closeSplitToGrid = () => {
                    if (state.view !== 'split') return;
                    if (!confirmLeaveDirtyEditor()) return;

                    state.contentAbort?.abort();
                    state.editorDirty = false;
                    clearTimeout(state.openTimer);
                    clearTimeout(state.closeTimer);

                    const finish = () => {
                        clearSplitAnimationClasses();
                        abortEditorPreview();
                        cancelMathRender(readerContent);
                        cancelMathRender(editorPreview);
                        splitView.classList.add('hidden');
                        splitView.classList.remove('is-rail-open');
                        trashView?.classList.add('hidden');
                        gridView.classList.remove('hidden');
                        state.view = 'grid';
                        setHeaderMeta();
                        const restoreCard = state.lastTriggerId ? findCardById(state.lastTriggerId) : null;
                        restoreCard?.focus?.({ preventScroll: true });
                    };

                    if (prefersReducedMotion()) {
                        finish();
                        return;
                    }

                    panel.classList.remove('is-animating');
                    panel.classList.add('is-closing');
                    panel.style.transformOrigin = state.lastDirection === 'from-left'
                        ? '0% 50%'
                        : state.lastDirection === 'from-right'
                            ? '100% 50%'
                            : '50% 50%';
                    panel.style.transform = 'scale(0.95, 0.96)';
                    panel.style.opacity = '0';

                    const onEnd = (event) => {
                        if (event.target === panel && event.propertyName === 'transform') {
                            panel.removeEventListener('transitionend', onEnd);
                            finish();
                        }
                    };
                    panel.addEventListener('transitionend', onEnd);
                    state.closeTimer = window.setTimeout(() => {
                        panel.removeEventListener('transitionend', onEnd);
                        finish();
                    }, 240);
                };

                const openNoteInSplit = (card, itemOverride = null) => {
                    const item = itemOverride || cardToItem(card);
                    const direction = card ? detectExpandDirection(card) : 'from-center';
                    abortEditorPreview();
                    cancelMathRender(editorPreview);
                    state.activeId = Number(item.id);
                    state.activeItem = item;
                    state.editorDirty = false;
                    if (readerShowRaw) readerShowRaw.checked = false;
                    syncReaderRawMode();
                    switchSubMode('read');
                    populateReader(item);
                    highlightActiveRailItem();

                    const startData = () => {
                        loadNoteContent(item);
                        if (!state.railInitialized) {
                            fetchRailPage({ cursor: null, append: false });
                        }
                    };

                    if (state.view === 'split') {
                        startData();
                        setMobileRailOpen(false);
                        return;
                    }
                    showSplitInPage({ card, direction, afterEnter: startData });
                };

                const formatDateLabel = (dateStr) => {
                    if (!dateStr || !/^\d{4}-\d{2}-\d{2}$/.test(dateStr)) return dateStr || '-';
                    const [y, m, d] = dateStr.split('-').map(Number);
                    const date = new Date(y, m - 1, d);
                    if (Number.isNaN(date.getTime())) return dateStr;
                    try {
                        return new Intl.DateTimeFormat('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }).format(date);
                    } catch {
                        return dateStr;
                    }
                };

                const syncEditorDateDisplay = (dateStr, labelOverride = '') => {
                    const label = labelOverride || formatDateLabel(dateStr);
                    if (editorDatePill) editorDatePill.textContent = label;
                    if (editorMetaDate) editorMetaDate.textContent = `Tanggal catatan · ${label}`;
                };

                const resizeEditorTextarea = () => {
                    if (!editorIsi) return;
                    editorIsi.style.height = 'auto';
                    editorIsi.style.height = `${Math.max(420, editorIsi.scrollHeight)}px`;
                };

                const openCreateEditor = () => {
                    if (guestMode) return;
                    if (!confirmLeaveDirtyEditor()) return;

                    abortEditorPreview();
                    state.activeId = null;
                    state.activeItem = null;
                    state.editorLoading = false;
                    state.editorDirty = false;
                    state.editorReturnToRead = false;
                    state.editorEditingRaw = false;
                    state.editorRenderedSource = '';
                    state.editorRenderedHtml = '';
                    clearEditorErrors();
                    if (editorSaveLabel) editorSaveLabel.textContent = 'Simpan';
                    if (editorJudul) editorJudul.value = '';
                    if (editorTanggal) editorTanggal.value = todayStr;
                    syncEditorDateDisplay(todayStr);
                    if (editorShowPreview) editorShowPreview.checked = true;
                    if (editorShowRaw) editorShowRaw.checked = false;
                    if (editorIsi) {
                        editorIsi.value = '';
                        resizeEditorTextarea();
                    }
                    syncEditorRawMode();
                    highlightActiveRailItem();

                    switchSubMode('create');
                    const afterEnter = () => {
                        if (!state.railInitialized) {
                            fetchRailPage({ cursor: null, append: false });
                        }
                        resizeEditorTextarea();
                        editorJudul?.focus({ preventScroll: true });
                    };

                    if (state.view === 'split') {
                        setMobileRailOpen(false);
                        afterEnter();
                        return;
                    }
                    showSplitInPage({ card: null, direction: 'from-center', afterEnter });
                };

                const openEditEditor = async (item, { card = null, returnToRead = true } = {}) => {
                    if (guestMode || !item) return;
                    if (!confirmLeaveDirtyEditor()) return;

                    abortEditorPreview();
                    state.activeId = Number(item.id);
                    state.activeItem = item;
                    state.editorLoading = true;
                    state.editorDirty = false;
                    state.editorReturnToRead = returnToRead;
                    state.editorEditingRaw = false;
                    state.editorRenderedSource = null;
                    state.editorRenderedHtml = null;
                    clearEditorErrors();

                    if (editorSaveLabel) editorSaveLabel.textContent = 'Simpan';
                    if (editorJudul) editorJudul.value = item.judul || '';
                    const initDate = item.tanggal || todayStr;
                    if (editorTanggal) editorTanggal.value = initDate;
                    syncEditorDateDisplay(initDate, item.tanggal_label || '');
                    if (editorShowPreview) editorShowPreview.checked = Boolean(item.show_preview);
                    if (editorShowRaw) editorShowRaw.checked = false;
                    if (editorIsi) {
                        editorIsi.value = '';
                        resizeEditorTextarea();
                    }
                    if (editorPreview) {
                        cancelMathRender(editorPreview);
                        editorPreview.classList.remove('catatan-rendered-long', 'whitespace-pre-wrap');
                        editorPreview.innerHTML = '<span class="text-xs text-gray-400 dark:text-slate-500">Memuat isi catatan...</span>';
                    }
                    editorIsi?.classList.add('hidden');
                    editorPreview?.classList.remove('hidden');
                    highlightActiveRailItem();

                    const direction = card ? detectExpandDirection(card) : 'from-center';
                    switchSubMode('edit');

                    const loadIntoForm = async () => {
                        if (!state.railInitialized) {
                            fetchRailPage({ cursor: null, append: false });
                        }
                        try {
                            const noteData = await fetchFullNote(item);
                            if (state.subMode !== 'edit' || Number(state.activeId) !== Number(item.id)) return;
                            state.activeItem = { ...item, ...noteData };
                            if (editorJudul) editorJudul.value = noteData.judul || '';
                            const loadedDate = noteData.tanggal || todayStr;
                            if (editorTanggal) editorTanggal.value = loadedDate;
                            syncEditorDateDisplay(loadedDate, noteData.tanggal === item.tanggal ? (item.tanggal_label || '') : '');
                            if (editorShowPreview) editorShowPreview.checked = Boolean(noteData.show_preview);
                            if (editorIsi) {
                                editorIsi.value = noteData.isi || '';
                                resizeEditorTextarea();
                            }
                            state.editorRenderedSource = noteData.isi || '';
                            state.editorRenderedHtml = noteData.rendered_html || '';
                            state.editorLoading = false;
                            state.editorDirty = false;
                            syncEditorRawMode();
                        } catch (error) {
                            if (error?.name === 'AbortError') return;
                            state.editorLoading = false;
                            if (editorAlert) {
                                editorAlert.textContent = 'Gagal memuat isi catatan untuk diedit.';
                                editorAlert.classList.remove('hidden');
                            }
                        }
                    };

                    if (state.view === 'split') {
                        setMobileRailOpen(false);
                        loadIntoForm();
                        return;
                    }
                    showSplitInPage({ card, direction, afterEnter: loadIntoForm });
                };

                const submitEditor = async (event) => {
                    event.preventDefault();
                    if (guestMode || state.editorSaving) return;
                    abortEditorPreview();
                    cancelMathRender(editorPreview);
                    clearEditorErrors();

                    const isEdit = state.subMode === 'edit' && state.activeItem && isSafeUrl(state.activeItem.show_url);
                    const targetUrl = isEdit ? state.activeItem.show_url : storeUrl;
                    if (!isSafeUrl(targetUrl)) return;

                    const payload = {
                        judul: (editorJudul?.value || '').trim(),
                        tanggal: editorTanggal?.value || todayStr,
                        isi: editorIsi?.value || '',
                        show_preview: Boolean(editorShowPreview?.checked),
                    };

                    state.editorSaving = true;
                    if (editorSaveBtn) editorSaveBtn.disabled = true;
                    if (editorSaveLabel) editorSaveLabel.textContent = 'Menyimpan...';

                    try {
                        const response = await fetch(targetUrl, {
                            method: isEdit ? 'PUT' : 'POST',
                            headers: {
                                ...jsonHeaders(),
                                'Content-Type': 'application/json',
                            },
                            body: JSON.stringify(payload),
                        });
                        const result = await response.json().catch(() => ({}));

                        if (response.status === 422 && result?.errors) {
                            if (result.errors.judul && editorErrJudul) {
                                editorErrJudul.textContent = result.errors.judul[0];
                                editorErrJudul.classList.remove('hidden');
                            }
                            if (result.errors.tanggal && editorErrTanggal) {
                                editorErrTanggal.textContent = result.errors.tanggal[0];
                                editorErrTanggal.classList.remove('hidden');
                            }
                            if (result.errors.isi && editorErrIsi) {
                                if (!editorShowRaw?.checked && !state.editorEditingRaw) {
                                    state.editorEditingRaw = true;
                                    syncEditorRawMode({ focusTextarea: true });
                                }
                                editorErrIsi.textContent = result.errors.isi[0];
                                editorErrIsi.classList.remove('hidden');
                            }
                            return;
                        }

                        if (!response.ok || !result?.data) {
                            throw new Error(result?.message || 'Gagal menyimpan catatan.');
                        }

                        const saved = result.data;
                        const savedIsi = String(saved.isi ?? payload.isi);
                        const savedHtml = String(saved.rendered_html ?? '');
                        cacheSet(saved.id, {
                            id: Number(saved.id),
                            judul: String(saved.judul || ''),
                            isi: savedIsi,
                            rendered_html: savedHtml,
                            tanggal: String(saved.tanggal || payload.tanggal),
                            show_preview: Boolean(saved.show_preview),
                        });
                        if (result.trash_count !== undefined) updateTrashCount(result.trash_count);

                        state.editorDirty = false;
                        state.editorRenderedSource = savedIsi;
                        state.editorRenderedHtml = savedHtml;
                        state.activeId = Number(saved.id);
                        state.activeItem = saved;
                        upsertGridCard(saved);
                        upsertRailItem(saved);
                        if (readerShowRaw) readerShowRaw.checked = false;
                        switchSubMode('read');
                        populateReader(saved);
                        readerTitle.textContent = saved.judul || '(Tanpa judul)';
                        applyReaderBody(savedIsi, savedHtml);
                        readerLoading?.classList.add('hidden');
                        readerError?.classList.add('hidden');
                        showToast(result.message || 'Catatan tersimpan.');
                    } catch (error) {
                        if (editorAlert) {
                            editorAlert.textContent = error?.message || 'Gagal menyimpan catatan.';
                            editorAlert.classList.remove('hidden');
                        }
                    } finally {
                        state.editorSaving = false;
                        if (editorSaveBtn) editorSaveBtn.disabled = false;
                        if (editorSaveLabel) editorSaveLabel.textContent = 'Simpan';
                    }
                };

                const trashSingleNote = async (item) => {
                    if (guestMode || !item || !isSafeUrl(item.destroy_url)) return;
                    if (!window.confirm('Pindahkan catatan ke sampah?')) return;

                    try {
                        const response = await fetch(item.destroy_url, {
                            method: 'DELETE',
                            headers: jsonHeaders(),
                        });
                        const result = await response.json().catch(() => ({}));
                        if (!response.ok) throw new Error(result?.message || 'Gagal memindahkan ke sampah.');

                        cacheDelete(item.id);
                        removeGridCard(item.id);
                        removeRailItem(item.id);
                        state.trashLoaded = false;
                        if (result.trash_count !== undefined) updateTrashCount(result.trash_count);
                        showToast(result.message || 'Catatan dipindahkan ke sampah.');

                        if (state.view === 'split' && Number(state.activeId) === Number(item.id)) {
                            state.editorDirty = false;
                            closeSplitToGrid();
                        }
                    } catch (error) {
                        showToast(error?.message || 'Gagal menghapus catatan.', 'error');
                    }
                };

                // ==================== MODE KELOLA ====================
                const syncManageSelectionUI = () => {
                    const cardList = getCards();
                    const selected = state.selectedIds.size;
                    if (manageSelectedCount) manageSelectedCount.textContent = String(selected);
                    if (manageBulkTrash) manageBulkTrash.disabled = selected === 0;
                    if (manageSelectAll) {
                        manageSelectAll.checked = cardList.length > 0 && selected === cardList.length;
                        manageSelectAll.indeterminate = selected > 0 && selected < cardList.length;
                    }
                    for (const card of cardList) {
                        const id = Number(card.dataset.catatanId);
                        const isSelected = state.selectedIds.has(id);
                        card.classList.toggle('is-selected', isSelected);
                        const cb = card.querySelector('[data-card-checkbox]');
                        if (cb) cb.checked = isSelected;
                    }
                };

                const toggleManageMode = () => {
                    if (guestMode) return;
                    if (state.view === 'split' && !confirmLeaveDirtyEditor()) return;
                    if (state.view !== 'grid') {
                        abortEditorPreview();
                        cancelMathRender(readerContent);
                        cancelMathRender(editorPreview);
                        state.editorDirty = false;
                        splitView.classList.add('hidden');
                        trashView?.classList.add('hidden');
                        gridView.classList.remove('hidden');
                        state.view = 'grid';
                    }

                    state.managing = !state.managing;
                    root.classList.toggle('is-managing', state.managing);
                    manageBar?.classList.toggle('hidden', !state.managing);
                    if (!state.managing) {
                        state.selectedIds.clear();
                        syncManageSelectionUI();
                    }
                    setHeaderMeta();
                    if (state.managing) {
                        window.setTimeout(() => manageSearchInput?.focus({ preventScroll: true }), 30);
                    }
                };

                const fetchFilteredGrid = async ({ page = 1, append = false } = {}) => {
                    if (guestMode || !railUrl) return;
                    state.gridAbort?.abort();
                    const controller = new AbortController();
                    state.gridAbort = controller;

                    const hasFilter = state.filterQuery !== '' || state.filterDateFrom !== '' || state.filterDateTo !== '' || state.filterSort !== 'latest';
                    state.filterActive = hasFilter;

                    if (!append) {
                        gridLoading?.classList.remove('hidden');
                        gridLoading?.classList.add('flex');
                        grid.classList.add('hidden');
                        gridEmpty?.classList.add('hidden');
                        ssrPagination?.classList.add('hidden');
                    }

                    try {
                        const url = new URL(railUrl, window.location.origin);
                        url.searchParams.set('with_preview', '1');
                        url.searchParams.set('per_page', '12');
                        url.searchParams.set('sort', state.filterSort);
                        url.searchParams.set('page', String(page));
                        if (state.filterQuery) url.searchParams.set('q', state.filterQuery);
                        if (state.filterDateFrom) url.searchParams.set('date_from', state.filterDateFrom);
                        if (state.filterDateTo) url.searchParams.set('date_to', state.filterDateTo);

                        const response = await fetch(url.toString(), {
                            signal: controller.signal,
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                        });
                        if (!response.ok) throw new Error('filter_failed');
                        const payload = await response.json();
                        if (controller.signal.aborted) return;

                        const items = Array.isArray(payload?.data) ? payload.data : [];
                        if (!append) {
                            grid.textContent = '';
                            state.selectedIds.clear();
                        }
                        const fragment = document.createDocumentFragment();
                        for (const item of items) {
                            fragment.appendChild(buildCardElement(item));
                        }
                        grid.appendChild(fragment);
                        state.filterNextPage = payload?.meta?.next_page ?? null;
                        gridFilterMoreWrap?.classList.toggle('hidden', !state.filterNextPage);
                        gridLoading?.classList.add('hidden');
                        gridLoading?.classList.remove('flex');
                        syncManageSelectionUI();
                        syncGridEmptyState();
                    } catch (error) {
                        if (error?.name === 'AbortError') return;
                        gridLoading?.classList.add('hidden');
                        gridLoading?.classList.remove('flex');
                        showToast('Gagal memuat hasil filter.', 'error');
                    }
                };

                const runBulkTrash = async () => {
                    const ids = [...state.selectedIds];
                    if (guestMode || !ids.length || !isSafeUrl(bulkTrashUrl)) return;
                    if (!window.confirm(`Pindahkan ${ids.length} catatan terpilih ke sampah?`)) return;

                    manageBulkTrash.disabled = true;
                    try {
                        const response = await fetch(bulkTrashUrl, {
                            method: 'POST',
                            headers: { ...jsonHeaders(), 'Content-Type': 'application/json' },
                            body: JSON.stringify({ catatan_ids: ids }),
                        });
                        const result = await response.json().catch(() => ({}));
                        if (!response.ok) throw new Error(result?.message || 'Gagal memindahkan catatan.');

                        ids.forEach((id) => {
                            cacheDelete(id);
                            removeGridCard(id);
                            removeRailItem(id);
                        });
                        state.selectedIds.clear();
                        state.trashLoaded = false;
                        if (result.trash_count !== undefined) updateTrashCount(result.trash_count);
                        syncManageSelectionUI();
                        showToast(result.message || `${ids.length} catatan dipindahkan ke sampah.`);
                    } catch (error) {
                        showToast(error?.message || 'Gagal memindahkan catatan.', 'error');
                        syncManageSelectionUI();
                    }
                };

                // ==================== MODE SAMPAH IN-PAGE ====================
                const syncTrashSelectionUI = () => {
                    const cbs = [...(trashList?.querySelectorAll('[data-trash-checkbox]') || [])];
                    const selected = state.trashSelectedIds.size;
                    if (trashSelectedCount) trashSelectedCount.textContent = String(selected);
                    if (trashBulkRestore) trashBulkRestore.disabled = selected === 0;
                    if (trashBulkDelete) trashBulkDelete.disabled = selected === 0;
                    if (trashSelectAll) {
                        trashSelectAll.checked = cbs.length > 0 && selected === cbs.length;
                        trashSelectAll.indeterminate = selected > 0 && selected < cbs.length;
                    }
                };

                const buildTrashRow = (item) => {
                    const row = document.createElement('div');
                    row.dataset.trashRow = '';
                    row.dataset.trashId = String(item.id);
                    row.className = 'flex flex-col gap-3 rounded-2xl border border-gray-100 bg-white p-4 shadow-sm sm:flex-row sm:items-center sm:justify-between dark:border-slate-800 dark:bg-slate-900/90';

                    const left = document.createElement('label');
                    left.className = 'flex min-w-0 flex-1 cursor-pointer items-start gap-3';

                    const cb = document.createElement('input');
                    cb.type = 'checkbox';
                    cb.dataset.trashCheckbox = '';
                    cb.value = String(item.id);
                    cb.checked = state.trashSelectedIds.has(Number(item.id));
                    cb.className = 'mt-1 h-4 w-4 shrink-0 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 dark:border-slate-600 dark:bg-slate-900';

                    const text = document.createElement('div');
                    text.className = 'min-w-0 flex-1';

                    const title = document.createElement('h4');
                    title.className = 'truncate text-sm font-semibold text-gray-900 dark:text-slate-100';
                    title.textContent = item.judul || '(Tanpa judul)';

                    const meta = document.createElement('p');
                    meta.className = 'mt-0.5 text-xs text-gray-500 dark:text-slate-400';
                    meta.textContent = `${item.tanggal_label || '-'} · Dihapus ${item.updated_label || '-'}`;

                    const preview = document.createElement('p');
                    preview.className = 'mt-1.5 line-clamp-2 text-xs text-gray-600 dark:text-slate-400';
                    preview.textContent = (item.preview_isi || '').trim() !== '' ? item.preview_isi : 'Preview disembunyikan';

                    text.appendChild(title);
                    text.appendChild(meta);
                    text.appendChild(preview);
                    left.appendChild(cb);
                    left.appendChild(text);

                    const actions = document.createElement('div');
                    actions.className = 'flex shrink-0 items-center gap-2 sm:pl-3';

                    const restoreBtn = document.createElement('button');
                    restoreBtn.type = 'button';
                    restoreBtn.dataset.trashRestore = '';
                    restoreBtn.dataset.url = item.restore_url || '';
                    restoreBtn.className = 'inline-flex h-8 items-center rounded-xl border border-emerald-200 bg-emerald-50 px-3 text-xs font-semibold text-emerald-700 transition hover:bg-emerald-100 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-300 dark:hover:bg-emerald-500/20';
                    restoreBtn.textContent = 'Pulihkan';

                    const delBtn = document.createElement('button');
                    delBtn.type = 'button';
                    delBtn.dataset.trashForceDelete = '';
                    delBtn.dataset.url = item.force_delete_url || '';
                    delBtn.className = 'inline-flex h-8 items-center rounded-xl border border-rose-200 bg-rose-50 px-3 text-xs font-semibold text-rose-700 transition hover:bg-rose-100 dark:border-rose-500/30 dark:bg-rose-500/10 dark:text-rose-300 dark:hover:bg-rose-500/20';
                    delBtn.textContent = 'Hapus';

                    actions.appendChild(restoreBtn);
                    actions.appendChild(delBtn);
                    row.appendChild(left);
                    row.appendChild(actions);
                    return row;
                };

                const fetchTrashPage = async ({ page = 1, append = false } = {}) => {
                    if (guestMode || !railUrl || !trashList) return;
                    state.trashAbort?.abort();
                    const controller = new AbortController();
                    state.trashAbort = controller;

                    if (!append) {
                        trashLoading?.classList.remove('hidden');
                        trashLoading?.classList.add('flex');
                        trashEmpty?.classList.add('hidden');
                        trashList.textContent = '';
                        state.trashSelectedIds.clear();
                    }

                    try {
                        const url = new URL(railUrl, window.location.origin);
                        url.searchParams.set('scope', 'trash');
                        url.searchParams.set('with_preview', '1');
                        url.searchParams.set('per_page', '15');
                        url.searchParams.set('page', String(page));

                        const response = await fetch(url.toString(), {
                            signal: controller.signal,
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                        });
                        if (!response.ok) throw new Error('trash_failed');
                        const payload = await response.json();
                        if (controller.signal.aborted) return;

                        const items = Array.isArray(payload?.data) ? payload.data : [];
                        const fragment = document.createDocumentFragment();
                        for (const item of items) fragment.appendChild(buildTrashRow(item));
                        trashList.appendChild(fragment);

                        state.trashLoaded = true;
                        state.trashNextPage = payload?.meta?.next_page ?? null;
                        trashMoreWrap?.classList.toggle('hidden', !state.trashNextPage);
                        trashLoading?.classList.add('hidden');
                        trashLoading?.classList.remove('flex');
                        trashEmpty?.classList.toggle('hidden', trashList.children.length > 0);
                        syncTrashSelectionUI();
                    } catch (error) {
                        if (error?.name === 'AbortError') return;
                        trashLoading?.classList.add('hidden');
                        trashLoading?.classList.remove('flex');
                        showToast('Gagal memuat daftar sampah.', 'error');
                    }
                };

                const openTrashView = () => {
                    if (guestMode || !trashView) return;
                    if (!confirmLeaveDirtyEditor()) return;
                    abortEditorPreview();
                    cancelMathRender(readerContent);
                    cancelMathRender(editorPreview);
                    state.editorDirty = false;
                    state.view = 'trash';
                    gridView.classList.add('hidden');
                    splitView.classList.add('hidden');
                    trashView.classList.remove('hidden');
                    setHeaderMeta();
                    if (!state.trashLoaded) {
                        fetchTrashPage({ page: 1, append: false });
                    }
                };

                const closeTrashToGrid = () => {
                    trashView?.classList.add('hidden');
                    splitView.classList.add('hidden');
                    gridView.classList.remove('hidden');
                    state.view = 'grid';
                    setHeaderMeta();
                };

                const runTrashItemAction = async (row, url, method, confirmMsg, successFallback, onRestored = null) => {
                    if (!isSafeUrl(url)) return;
                    if (confirmMsg && !window.confirm(confirmMsg)) return;
                    try {
                        const response = await fetch(url, { method, headers: jsonHeaders() });
                        const result = await response.json().catch(() => ({}));
                        if (!response.ok) throw new Error(result?.message || 'Aksi gagal.');

                        const id = Number(row.dataset.trashId);
                        row.remove();
                        state.trashSelectedIds.delete(id);
                        if (result.trash_count !== undefined) updateTrashCount(result.trash_count);
                        trashEmpty?.classList.toggle('hidden', trashList.children.length > 0);
                        syncTrashSelectionUI();
                        if (onRestored && result.data) {
                            onRestored(result.data);
                        }
                        showToast(result.message || successFallback);
                    } catch (error) {
                        showToast(error?.message || 'Aksi gagal.', 'error');
                    }
                };

                const runTrashBulkAction = async (url, confirmMsg, isRestore) => {
                    const ids = [...state.trashSelectedIds];
                    if (!ids.length || !isSafeUrl(url)) return;
                    if (!window.confirm(confirmMsg.replace('{n}', String(ids.length)))) return;
                    try {
                        const response = await fetch(url, {
                            method: 'POST',
                            headers: { ...jsonHeaders(), 'Content-Type': 'application/json' },
                            body: JSON.stringify({ catatan_ids: ids }),
                        });
                        const result = await response.json().catch(() => ({}));
                        if (!response.ok) throw new Error(result?.message || 'Aksi massal gagal.');
                        if (result.trash_count !== undefined) updateTrashCount(result.trash_count);
                        showToast(result.message || 'Berhasil.');
                        if (isRestore) {
                            state.railInitialized = false;
                            fetchFilteredGrid({ page: 1, append: false });
                        }
                        fetchTrashPage({ page: 1, append: false });
                    } catch (error) {
                        showToast(error?.message || 'Aksi massal gagal.', 'error');
                    }
                };

                // ==================== SEARCH ====================
                const runRailSearch = (rawValue) => {
                    const nextQuery = rawValue.trim().slice(0, 120);
                    railSearchClear?.classList.toggle('hidden', nextQuery === '');
                    railSearchClear?.classList.toggle('inline-flex', nextQuery !== '');
                    if (nextQuery === state.railQuery && state.railInitialized) return;
                    state.railQuery = nextQuery;
                    state.railNextCursor = null;
                    state.railCapped = false;
                    if (railListWrap) railListWrap.scrollTop = 0;
                    fetchRailPage({ cursor: null, append: false });
                };

                // ==================== EVENT DELEGATION & LISTENERS ====================
                const abortAll = new AbortController();
                const sig = { signal: abortAll.signal };

                btnManage?.addEventListener('click', toggleManageMode, sig);
                btnTrash?.addEventListener('click', () => (state.view === 'trash' ? closeTrashToGrid() : openTrashView()), sig);
                btnNew?.addEventListener('click', openCreateEditor, sig);
                railNewBtn?.addEventListener('click', openCreateEditor, sig);
                trashBackBtn?.addEventListener('click', closeTrashToGrid, sig);

                // Grid delegated click & keyboard
                grid.addEventListener('click', (event) => {
                    const card = event.target.closest('[data-catatan-card]');
                    if (!card) return;
                    const id = Number(card.dataset.catatanId);

                    if (event.target.closest('[data-card-checkbox]')) {
                        const cb = card.querySelector('[data-card-checkbox]');
                        if (cb?.checked) state.selectedIds.add(id);
                        else state.selectedIds.delete(id);
                        syncManageSelectionUI();
                        return;
                    }
                    if (event.target.closest('[data-card-edit]')) {
                        openEditEditor(cardToItem(card), { card, returnToRead: true });
                        return;
                    }
                    if (event.target.closest('[data-card-delete]')) {
                        trashSingleNote(cardToItem(card));
                        return;
                    }
                    if (state.managing && !event.target.closest('[data-catatan-toggle]')) {
                        if (state.selectedIds.has(id)) state.selectedIds.delete(id);
                        else state.selectedIds.add(id);
                        syncManageSelectionUI();
                        return;
                    }
                    openNoteInSplit(card);
                }, sig);

                grid.addEventListener('keydown', (event) => {
                    const card = event.target.closest('[data-catatan-card]');
                    if (!card || event.target !== card) return;
                    if (event.key === 'Enter' || event.key === ' ') {
                        event.preventDefault();
                        openNoteInSplit(card);
                    }
                }, sig);

                // Manage bar listeners
                manageSearchForm?.addEventListener('submit', (e) => {
                    e.preventDefault();
                    clearTimeout(state.manageSearchTimer);
                    state.filterQuery = (manageSearchInput?.value || '').trim().slice(0, 120);
                    fetchFilteredGrid({ page: 1, append: false });
                }, sig);
                manageSearchInput?.addEventListener('input', () => {
                    clearTimeout(state.manageSearchTimer);
                    state.manageSearchTimer = window.setTimeout(() => {
                        state.filterQuery = (manageSearchInput.value || '').trim().slice(0, 120);
                        fetchFilteredGrid({ page: 1, append: false });
                    }, 300);
                }, sig);
                manageFilterToggle?.addEventListener('click', () => {
                    const open = manageFilters?.classList.toggle('hidden') === false;
                    manageFilterToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
                }, sig);
                manageApply?.addEventListener('click', () => {
                    state.filterQuery = (manageSearchInput?.value || '').trim().slice(0, 120);
                    state.filterDateFrom = manageDateFrom?.value || '';
                    state.filterDateTo = manageDateTo?.value || '';
                    state.filterSort = manageSort?.value || 'latest';
                    fetchFilteredGrid({ page: 1, append: false });
                }, sig);
                manageReset?.addEventListener('click', () => {
                    if (manageSearchInput) manageSearchInput.value = '';
                    if (manageDateFrom) manageDateFrom.value = '';
                    if (manageDateTo) manageDateTo.value = '';
                    if (manageSort) manageSort.value = 'latest';
                    state.filterQuery = '';
                    state.filterDateFrom = '';
                    state.filterDateTo = '';
                    state.filterSort = 'latest';
                    fetchFilteredGrid({ page: 1, append: false });
                }, sig);
                manageSelectAll?.addEventListener('change', () => {
                    const check = Boolean(manageSelectAll.checked);
                    state.selectedIds.clear();
                    if (check) {
                        getCards().forEach((c) => state.selectedIds.add(Number(c.dataset.catatanId)));
                    }
                    syncManageSelectionUI();
                }, sig);
                manageBulkTrash?.addEventListener('click', runBulkTrash, sig);
                gridFilterMoreBtn?.addEventListener('click', () => {
                    if (state.filterNextPage) fetchFilteredGrid({ page: state.filterNextPage, append: true });
                }, sig);

                // Reader & Editor listeners
                readerClose?.addEventListener('click', closeSplitToGrid, sig);
                readerEditBtn?.addEventListener('click', () => openEditEditor(state.activeItem, { returnToRead: true }), sig);
                readerDeleteBtn?.addEventListener('click', () => trashSingleNote(state.activeItem), sig);
                readerRetry?.addEventListener('click', () => {
                    if (state.activeItem) loadNoteContent(state.activeItem);
                }, sig);
                railToggleBtn?.addEventListener('click', () => setMobileRailOpen(!splitView.classList.contains('is-rail-open')), sig);
                railCloseBtn?.addEventListener('click', () => setMobileRailOpen(false), sig);

                const handleEditorBack = () => {
                    if (!confirmLeaveDirtyEditor()) return;
                    abortEditorPreview();
                    cancelMathRender(editorPreview);
                    state.editorDirty = false;
                    if (state.editorReturnToRead && state.activeItem) {
                        switchSubMode('read');
                        populateReader(state.activeItem);
                        loadNoteContent(state.activeItem);
                    } else {
                        closeSplitToGrid();
                    }
                };
                editorBackBtn?.addEventListener('click', handleEditorBack, sig);
                editorCancelBtn?.addEventListener('click', handleEditorBack, sig);
                editorDateTrigger?.addEventListener('click', () => {
                    if (!editorTanggal) return;
                    if (typeof editorTanggal.showPicker === 'function') {
                        try {
                            editorTanggal.showPicker();
                            return;
                        } catch {}
                    }
                    editorTanggal.focus();
                    editorTanggal.click();
                }, sig);
                editorTanggal?.addEventListener('change', () => {
                    syncEditorDateDisplay(editorTanggal.value || todayStr);
                }, sig);
                const EDITOR_CONTROL_SELECTOR = '[data-editor-save], [data-editor-cancel], [data-editor-back], [data-editor-show-raw], [data-editor-show-preview], [data-editor-date-trigger], label';
                paneEditor?.addEventListener('pointerdown', (event) => {
                    if (event.target.closest(EDITOR_CONTROL_SELECTOR)) {
                        state.skipNextBlurRender = true;
                        window.setTimeout(() => { state.skipNextBlurRender = false; }, 0);
                    }
                }, sig);
                readerShowRaw?.addEventListener('change', syncReaderRawMode, sig);
                editorShowRaw?.addEventListener('change', () => {
                    state.editorEditingRaw = false;
                    syncEditorRawMode({ focusTextarea: Boolean(editorShowRaw.checked) });
                }, sig);
                editorPreview?.addEventListener('click', (event) => {
                    if (state.editorLoading || event.target.closest('a')) return;
                    const sel = window.getSelection?.();
                    if (sel && !sel.isCollapsed && sel.toString().trim() !== '') return;
                    if (!editorIsi) return;
                    state.editorEditingRaw = true;
                    syncEditorRawMode({ focusTextarea: true });
                }, sig);
                editorPreview?.addEventListener('focus', (event) => {
                    if (state.editorLoading || event.target !== editorPreview || state.editorEditingRaw || editorShowRaw?.checked) return;
                    if (!editorPreview.matches(':focus-visible') || !editorIsi) return;
                    state.editorEditingRaw = true;
                    syncEditorRawMode({ focusTextarea: true });
                }, sig);
                editorPreview?.addEventListener('keydown', (event) => {
                    if (state.editorLoading || event.target !== editorPreview || state.editorEditingRaw || editorShowRaw?.checked) return;
                    if (event.key !== 'Enter' && event.key !== ' ') return;
                    event.preventDefault();
                    if (!editorIsi) return;
                    state.editorEditingRaw = true;
                    syncEditorRawMode({ focusTextarea: true });
                }, sig);
                editorIsi?.addEventListener('paste', () => {
                    const wasEmptyBeforePaste = (editorIsi.value || '').trim() === '';
                    window.clearTimeout(state.pasteTimer);
                    state.pasteTimer = window.setTimeout(() => {
                        state.pasteTimer = null;
                        if (!editorIsi) return;
                        state.editorDirty = true;
                        resizeEditorTextarea();
                        if (!wasEmptyBeforePaste || editorShowRaw?.checked) return;
                        if (editorIsi.value.trim() === '') return;
                        state.editorEditingRaw = false;
                        syncEditorRawMode();
                    }, 0);
                }, sig);
                editorIsi?.addEventListener('blur', (event) => {
                    if (!state.editorEditingRaw || editorShowRaw?.checked) return;
                    if (state.skipNextBlurRender || event.relatedTarget?.closest?.(EDITOR_CONTROL_SELECTOR)) return;
                    state.editorEditingRaw = false;
                    syncEditorRawMode();
                }, sig);
                editorIsi?.addEventListener('input', resizeEditorTextarea, sig);
                paneEditor?.addEventListener('submit', submitEditor, sig);
                paneEditor?.addEventListener('input', () => { state.editorDirty = true; }, sig);
                paneEditor?.addEventListener('change', (event) => {
                    if (event.target === editorShowRaw) return;
                    state.editorDirty = true;
                }, sig);

                // Rail delegated click & search
                railList?.addEventListener('click', (event) => {
                    const btn = event.target.closest('[data-rail-item]');
                    if (!btn) return;
                    const item = state.railItemMap.get(Number(btn.dataset.railItemId));
                    if (!item || !confirmLeaveDirtyEditor()) return;
                    state.editorDirty = false;
                    openNoteInSplit(findCardById(item.id), item);
                }, sig);
                railRetry?.addEventListener('click', () => {
                    const useAppend = state.railItemMap.size > 0 && Boolean(state.railNextCursor);
                    fetchRailPage({ cursor: useAppend ? state.railNextCursor : null, append: useAppend });
                }, sig);
                railLoadMore?.addEventListener('click', () => {
                    if (state.railHasMore && !state.railLoading && !state.railCapped && state.railNextCursor) {
                        fetchRailPage({ cursor: state.railNextCursor, append: true });
                    }
                }, sig);
                railSearchForm?.addEventListener('submit', (e) => {
                    e.preventDefault();
                    clearTimeout(state.searchTimer);
                    runRailSearch(railSearchInput?.value || '');
                }, sig);
                railSearchInput?.addEventListener('input', () => {
                    const val = railSearchInput.value || '';
                    railSearchClear?.classList.toggle('hidden', val.trim() === '');
                    railSearchClear?.classList.toggle('inline-flex', val.trim() !== '');
                    clearTimeout(state.searchTimer);
                    state.searchTimer = window.setTimeout(() => runRailSearch(val), 280);
                }, sig);
                railSearchClear?.addEventListener('click', () => {
                    if (railSearchInput) {
                        railSearchInput.value = '';
                        railSearchInput.focus();
                    }
                    clearTimeout(state.searchTimer);
                    runRailSearch('');
                }, sig);

                // Trash listeners
                trashList?.addEventListener('click', (event) => {
                    const row = event.target.closest('[data-trash-row]');
                    if (!row) return;
                    const id = Number(row.dataset.trashId);
                    if (event.target.closest('[data-trash-checkbox]')) {
                        const cb = row.querySelector('[data-trash-checkbox]');
                        if (cb?.checked) state.trashSelectedIds.add(id);
                        else state.trashSelectedIds.delete(id);
                        syncTrashSelectionUI();
                        return;
                    }
                    const restoreBtn = event.target.closest('[data-trash-restore]');
                    if (restoreBtn) {
                        runTrashItemAction(row, restoreBtn.dataset.url, 'PATCH', null, 'Catatan berhasil dipulihkan.', (restored) => {
                            upsertGridCard(restored);
                            if (state.railInitialized) upsertRailItem(restored);
                        });
                        return;
                    }
                    const delBtn = event.target.closest('[data-trash-force-delete]');
                    if (delBtn) {
                        runTrashItemAction(row, delBtn.dataset.url, 'DELETE', 'Hapus permanen catatan ini?', 'Catatan dihapus permanen.');
                    }
                }, sig);
                trashSelectAll?.addEventListener('change', () => {
                    const check = Boolean(trashSelectAll.checked);
                    state.trashSelectedIds.clear();
                    trashList?.querySelectorAll('[data-trash-checkbox]').forEach((cb) => {
                        cb.checked = check;
                        if (check) state.trashSelectedIds.add(Number(cb.value));
                    });
                    syncTrashSelectionUI();
                }, sig);
                trashBulkRestore?.addEventListener('click', () => runTrashBulkAction(bulkRestoreUrl, 'Pulihkan {n} catatan terpilih?', true), sig);
                trashBulkDelete?.addEventListener('click', () => runTrashBulkAction(bulkForceDeleteUrl, 'Hapus permanen {n} catatan terpilih? Tindakan ini tidak bisa dibatalkan.', false), sig);
                trashMoreBtn?.addEventListener('click', () => {
                    if (state.trashNextPage) fetchTrashPage({ page: state.trashNextPage, append: true });
                }, sig);

                // Keyboard shortcuts
                document.addEventListener('keydown', (event) => {
                    if (event.key === 'Escape') {
                        if (state.view === 'split') {
                            event.preventDefault();
                            if (splitView.classList.contains('is-rail-open') && window.innerWidth < 1024) {
                                setMobileRailOpen(false);
                            } else {
                                closeSplitToGrid();
                            }
                        } else if (state.view === 'trash') {
                            event.preventDefault();
                            closeTrashToGrid();
                        }
                    }
                }, sig);

                // Infinite scroll inside right rail
                if ('IntersectionObserver' in window && railListWrap && railSentinel) {
                    state.observer = new IntersectionObserver((entries) => {
                        if (state.view !== 'split' || state.railLoading || !state.railHasMore || state.railCapped || !state.railNextCursor) return;
                        if (entries.some((entry) => entry.isIntersecting)) {
                            fetchRailPage({ cursor: state.railNextCursor, append: true });
                        }
                    }, {
                        root: railListWrap,
                        rootMargin: '120px',
                        threshold: 0,
                    });
                    state.observer.observe(railSentinel);
                }

                // Cleanup hook for persistent-sidebar soft navigation
                cleanupActive = () => {
                    abortAll.abort();
                    state.railAbort?.abort();
                    state.contentAbort?.abort();
                    abortEditorPreview();
                    state.gridAbort?.abort();
                    state.trashAbort?.abort();
                    cancelMathRender(readerContent);
                    cancelMathRender(editorPreview);
                    state.observer?.disconnect();
                    clearTimeout(state.searchTimer);
                    clearTimeout(state.manageSearchTimer);
                    clearTimeout(state.openTimer);
                    clearTimeout(state.closeTimer);
                    clearTimeout(state.toastTimer);
                };
            };

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', initCatatanWorkspace, { once: true });
            } else {
                initCatatanWorkspace();
            }
            document.addEventListener('polylife:before-swap', () => {
                if (cleanupActive) {
                    cleanupActive();
                    cleanupActive = null;
                }
            });
            document.addEventListener('polylife:page-init', initCatatanWorkspace);
        })();
    </script>
@endpush
