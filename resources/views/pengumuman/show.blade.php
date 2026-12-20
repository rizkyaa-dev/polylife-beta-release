{{-- resources/views/pengumuman/show.blade.php --}}
@extends('layouts.app')

@section('page_title', 'Detail Pengumuman')
@section('page_description', 'Informasi lengkap dari admin afiliasi.')

@section('page_actions')
    <a href="{{ route('pengumuman.index') }}"
       class="inline-flex items-center justify-center rounded-2xl border border-slate-200/80 bg-white px-4 py-2 text-sm font-semibold text-slate-600 shadow-sm transition hover:border-indigo-200 hover:text-indigo-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300 dark:hover:text-indigo-200">
        Kembali
    </a>
@endsection

@section('content')
@php
    $creator = $broadcast->creator;
    $creatorName = $broadcast->creatorName();
    $creatorAvatar = $creator?->profileAvatar;
    $creatorAvatarUrl = $creator && $creatorAvatar
        ? route('pengumuman.creator-avatar', [
            'user' => $creator->id,
            'v' => strtotime((string) $creatorAvatar->updated_at) ?: null,
        ], false)
        : null;
    $creatorInitial = strtoupper(mb_substr($creatorName ?: 'A', 0, 1));
@endphp
<div class="grid gap-6 xl:grid-cols-3">
    <div class="min-w-0 [overflow-wrap:anywhere] xl:col-span-2 rounded-2xl border border-gray-100 bg-white p-4 sm:p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <div class="flex flex-wrap items-center gap-3 text-xs text-slate-500 dark:text-slate-400">
            <div class="inline-flex h-9 w-9 shrink-0 items-center justify-center overflow-hidden rounded-full bg-indigo-100 text-sm font-bold text-indigo-700 dark:bg-indigo-500/20 dark:text-indigo-100">
                @if ($creatorAvatarUrl)
                    <img src="{{ $creatorAvatarUrl }}" alt="Foto profil {{ $creatorName }}" width="36" height="36" decoding="async" class="h-full w-full object-cover">
                @else
                    {{ $creatorInitial }}
                @endif
            </div>
            <div class="min-w-0">
                <p class="truncate text-sm font-semibold text-slate-800 dark:text-slate-100">{{ $creatorName }}</p>
                <p class="text-xs text-slate-500 dark:text-slate-400">{{ optional($broadcast->published_at)->format('d M Y H:i') }}</p>
            </div>
            @if ($broadcast->target_mode === \App\Models\AffiliationBroadcast::TARGET_MODE_GLOBAL)
                <span class="inline-flex items-center rounded-full bg-indigo-50 px-2 py-0.5 font-semibold text-indigo-700 dark:bg-indigo-500/10 dark:text-indigo-100">Global</span>
            @endif
        </div>

        <h2 class="mt-2 text-2xl font-semibold text-slate-900 dark:text-slate-100">{{ $broadcast->title }}</h2>

        @if ($broadcast->image_path)
            <img src="{{ $broadcast->image_url }}"
                 alt="Gambar pengumuman"
                 decoding="async"
                 fetchpriority="high"
                 class="mx-auto mt-4 block h-auto max-w-full rounded-xl object-contain">
        @endif

        <div class="mt-5 space-y-4 text-left text-base leading-7 text-slate-700 dark:text-slate-200">
            @foreach (preg_split('/\n[ \t]*\n+/', str_replace(["\r\n", "\r"], "\n", trim($broadcast->body))) as $paragraph)
                <p>{!! nl2br(preg_replace('/(?<!\w)\*([^*\n]+)\*(?!\w)/u', '<strong>$1</strong>', e($paragraph)), false) !!}</p>
            @endforeach
        </div>
    </div>

    <aside class="rounded-2xl border border-gray-100 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <h3 class="text-sm font-semibold uppercase tracking-wide text-slate-700 dark:text-slate-200">Pengumuman Lainnya</h3>
        <div class="mt-3 space-y-3">
            @forelse ($relatedBroadcasts as $related)
                <a href="{{ route('pengumuman.show', $related) }}"
                   class="block rounded-xl border border-slate-200 px-3 py-2 transition hover:border-indigo-300 dark:border-slate-700 dark:hover:border-indigo-400/40">
                    <p class="text-sm font-semibold text-slate-800 dark:text-slate-100">{{ $related->title }}</p>
                    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ optional($related->published_at)->format('d M Y H:i') }}</p>
                </a>
            @empty
                <p class="text-sm text-slate-500 dark:text-slate-400">Tidak ada pengumuman lain.</p>
            @endforelse
        </div>
    </aside>
</div>
@endsection
