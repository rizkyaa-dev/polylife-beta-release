@php
    $tokenText = static fn (array $tokens, string $key): string => ($tokens['status'] ?? 'unknown') === 'unknown'
        ? '—' : (($tokens['status'] ?? '') === 'partial' ? '≥' : '').number_format($tokens[$key] ?? 0);
    $measurementLabel = match ($latestRunTokens['status'] ?? 'unknown') {
        'complete' => 'Tercatat', 'partial' => 'Sebagian tercatat', default => 'Belum tercatat',
    };
    $costProfile = config('ai_cost.enabled')
        && strtolower((string) config('services.ai_provider')) === 'deepseek'
        && in_array(strtolower((string) config('services.deepseek.model')), config('ai_cost.models', []), true)
        ? config('ai_cost.profile') : null;

    $activeEntitlement = $entitlement ?? ($aiEntitlement ?? []);
    $isUnlimitedQuota = (bool) ($activeEntitlement['bypass_limits'] ?? false);

    $formatResetCountdown = static function (?string $iso): string {
        if (! $iso) {
            return 'Mulai saat chat pertama';
        }
        try {
            $target = \Illuminate\Support\Carbon::parse($iso);
            $diffSeconds = max(0, (int) now()->diffInSeconds($target, false));
            if ($diffSeconds < 60) {
                return 'Reset sebentar lagi';
            }
            $totalMinutes = (int) floor($diffSeconds / 60);
            $days = intdiv($totalMinutes, 1440);
            $hours = intdiv($totalMinutes % 1440, 60);
            $minutes = $totalMinutes % 60;

            if ($days > 0) {
                return $hours > 0 ? "Reset dalam {$days} hari {$hours} jam" : "Reset dalam {$days} hari";
            }
            if ($hours > 0) {
                return $minutes > 0 ? "Reset dalam {$hours} jam {$minutes} mnt" : "Reset dalam {$hours} jam";
            }

            return "Reset dalam {$minutes} mnt";
        } catch (\Throwable) {
            return 'Mulai saat chat pertama';
        }
    };

    $hasWeeklyGate = ($activeEntitlement['weekly_token_limit'] ?? null) !== null && (int) $activeEntitlement['weekly_token_limit'] > 0;
    $quotaBuckets = [];
    foreach ([
        'weekly' => ['short' => 'mg', 'label' => 'Batas mingguan', 'limitKey' => 'weekly_token_limit', 'usedKey' => 'weekly_tokens_used', 'resetKey' => 'weekly_resets_at'],
        'five_hour' => ['short' => '5j', 'label' => 'Batas 5 jam', 'limitKey' => 'five_hour_token_limit', 'usedKey' => 'five_hour_tokens_used', 'resetKey' => 'five_hour_resets_at'],
        'monthly' => ['short' => 'bln', 'label' => 'Batas bulanan', 'limitKey' => 'monthly_token_limit', 'usedKey' => 'monthly_tokens_used', 'resetKey' => 'monthly_resets_at'],
    ] as $key => $meta) {
        if ($key === 'monthly' && $hasWeeklyGate) {
            continue;
        }
        $limit = $activeEntitlement[$meta['limitKey']] ?? null;
        if ($limit === null || (int) $limit <= 0) {
            continue;
        }
        $limitInt = (int) $limit;
        $usedInt = max(0, (int) ($activeEntitlement[$meta['usedKey']] ?? 0));
        $usedPct = min(100, (int) round(($usedInt / $limitInt) * 100));
        $remainingPct = max(0, 100 - $usedPct);
        $quotaBuckets[$key] = [
            'key' => $key,
            'short' => $meta['short'],
            'label' => $meta['label'],
            'remainingPct' => $remainingPct,
            'tone' => $remainingPct < 10 ? 'danger' : ($remainingPct < 25 ? 'warn' : 'normal'),
            'resetLabel' => $formatResetCountdown($activeEntitlement[$meta['resetKey']] ?? null),
        ];
    }

    $primaryBucket = null;
    foreach (['five_hour', 'weekly', 'monthly'] as $priorityKey) {
        if (! isset($quotaBuckets[$priorityKey])) {
            continue;
        }
        $primaryBucket = $quotaBuckets[$priorityKey];
        break;
    }

    $pillRingCircumference = 43.98;
    $itemRingCircumference = 47.12;
    $primaryRemainingPct = $primaryBucket['remainingPct'] ?? 100;
    $pillRingOffset = round($pillRingCircumference * (1 - ($primaryRemainingPct / 100)), 2);
    $quotaTone = ($isUnlimitedQuota || $primaryBucket === null) ? 'normal' : $primaryBucket['tone'];
@endphp
<div class="ai-token-counter" data-ai-token-counter
    @if($costProfile) data-cost-profile="{{ json_encode($costProfile) }}" @endif
    data-latest-status="{{ $latestRunTokens['status'] ?? 'unknown' }}"
    data-latest-prompt="{{ $latestRunTokens['prompt'] ?? 0 }}"
    data-latest-completion="{{ $latestRunTokens['completion'] ?? 0 }}"
    data-latest-total="{{ $latestRunTokens['total'] ?? 0 }}"
    data-session-status="{{ $sessionTokens['status'] ?? 'unknown' }}"
    data-session-prompt="{{ $sessionTokens['prompt'] ?? 0 }}"
    data-session-completion="{{ $sessionTokens['completion'] ?? 0 }}"
    data-session-total="{{ $sessionTokens['total'] ?? 0 }}">
    <button type="button" class="ai-token-pill" data-ai-token-trigger data-quota-tone="{{ $quotaTone }}" aria-label="Sisa kuota AI" aria-haspopup="true" aria-expanded="false" title="Sisa kuota paket AI">
        @if($isUnlimitedQuota)
            <span class="ai-quota-infinity" aria-hidden="true">&infin;</span>
            <span class="ai-token-text">
                <span class="ai-quota-pill-text" data-ai-quota-pill-text>Unlimited</span>
            </span>
        @elseif($primaryBucket !== null)
            <svg class="ai-quota-ring" viewBox="0 0 20 20" aria-hidden="true">
                <circle class="ai-quota-ring-track" cx="10" cy="10" r="7" />
                <circle class="ai-quota-ring-progress" cx="10" cy="10" r="7" stroke-dasharray="{{ $pillRingCircumference }}" stroke-dashoffset="{{ $pillRingOffset }}" data-ai-quota-ring-progress />
            </svg>
            <span class="ai-token-text">
                <span class="ai-quota-pill-text" data-ai-quota-pill-text>{{ $primaryRemainingPct }}%</span>
            </span>
        @else
            <span class="ai-token-icon" aria-hidden="true"><x-ai.icon name="tokens" /></span>
            <span class="ai-token-text">
                <span class="ai-quota-pill-text" data-ai-quota-pill-text>Aktif</span>
            </span>
        @endif
    </button>
    <div class="ai-token-popover" data-ai-token-popover hidden role="dialog" aria-label="Kuota AI">
        <div class="ai-token-popover-head">
            <strong>Kuota AI</strong>
            <span class="ai-token-badge" data-ai-quota-plan>{{ $activeEntitlement['plan_name'] ?? 'Free' }}</span>
        </div>
        <div class="ai-quota-list" data-ai-quota-buckets>
            @if($isUnlimitedQuota)
                <div class="ai-quota-item">
                    <div class="ai-quota-item-meta">
                        <span class="ai-quota-item-title">Tanpa batas</span>
                        <span class="ai-quota-item-sub">Bypass Super Admin</span>
                    </div>
                    <span class="ai-quota-infinity" aria-hidden="true">&infin;</span>
                </div>
            @elseif($quotaBuckets === [])
                <div class="ai-quota-item">
                    <div class="ai-quota-item-meta">
                        <span class="ai-quota-item-title">Paket aktif</span>
                        <span class="ai-quota-item-sub">Tanpa batas token</span>
                    </div>
                </div>
            @else
                @foreach($quotaBuckets as $bucket)
                    @php
                        $itemOffset = round($itemRingCircumference * (1 - ($bucket['remainingPct'] / 100)), 2);
                    @endphp
                    <div class="ai-quota-item" data-ai-quota-bucket="{{ $bucket['key'] }}" data-quota-tone="{{ $bucket['tone'] }}">
                        <div class="ai-quota-item-meta">
                            <span class="ai-quota-item-title">{{ $bucket['label'] }}</span>
                            <span class="ai-quota-item-sub" data-ai-quota-reset>{{ $bucket['resetLabel'] }}</span>
                        </div>
                        <div class="ai-quota-item-right">
                            <span class="ai-quota-item-pct" data-ai-quota-pct>{{ $bucket['remainingPct'] }}% tersisa</span>
                            <svg class="ai-quota-item-ring" viewBox="0 0 22 22" aria-hidden="true">
                                <circle class="ai-quota-ring-track" cx="11" cy="11" r="7.5" />
                                <circle class="ai-quota-ring-progress" cx="11" cy="11" r="7.5" stroke-dasharray="{{ $itemRingCircumference }}" stroke-dashoffset="{{ $itemOffset }}" data-ai-quota-item-ring />
                            </svg>
                        </div>
                    </div>
                @endforeach
            @endif
        </div>
        <div class="ai-token-popover-divider"></div>
        <div class="ai-quota-foot">
            <a href="{{ route('ai-subscription.index') }}" class="ai-quota-link">Kelola Paket &rarr;</a>
        </div>

        <div hidden aria-hidden="true">
            <strong>Pengiriman Terakhir</strong>
            <span data-ai-token-measurement>{{ $measurementLabel }}</span>
            <strong data-ai-token-detail-in>{{ $tokenText($latestRunTokens, 'prompt') }}</strong>
            <strong data-ai-token-detail-out>{{ $tokenText($latestRunTokens, 'completion') }}</strong>
            <strong data-ai-token-detail-total>{{ $tokenText($latestRunTokens, 'total') }}</strong>
            <div data-ai-token-draft-row hidden><strong data-ai-token-draft-estimate></strong></div>
            <span data-ai-token-session-total>{{ $tokenText($sessionTokens, 'total') }} tok</span>
            <span data-ai-token-in>{{ $tokenText($sessionTokens, 'prompt') }} in</span>
            <span data-ai-token-out>{{ $tokenText($sessionTokens, 'completion') }} out</span>
            @if($costProfile)
                <span data-ai-token-cost-latest>—</span>
                <span data-ai-token-cost-input>—</span>
                <span data-ai-token-cost-output>—</span>
                <span data-ai-token-cost-session>—</span>
                @include('ai.partials.token-cost-summary')
            @endif
        </div>
    </div>
</div>
