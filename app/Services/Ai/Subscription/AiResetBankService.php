<?php

namespace App\Services\Ai\Subscription;

use App\Models\AiResetBank;
use App\Models\AiResetBankEvent;
use App\Models\AiResetTicket;
use App\Models\AiUsageLedger;
use App\Models\User;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AiResetBankService
{
    public const MIN_REMAINING_RATIO = 0.20;
    public const BANK_CAPTURE_RATIO = 0.80;
    public const IDLE_CAPTURE_RATIO = 0.40;
    public const EXPIRED_TICKET_REFUND_RATIO = 0.20;
    public const FIVE_HOUR_CLAIM_COOLDOWN_DAYS = 7;

    public const CYCLE_DAYS = [
        AiUsageLedgerService::PERIOD_WEEKLY => 7,
        AiUsageLedgerService::PERIOD_MONTHLY => 30,
    ];

    public const TICKET_TTL_DAYS = [
        AiUsageLedgerService::PERIOD_FIVE_HOUR => 7,
        AiUsageLedgerService::PERIOD_WEEKLY => 30,
        AiUsageLedgerService::PERIOD_MONTHLY => 90,
    ];

    public function __construct(
        private readonly AiEntitlementResolver $entitlementResolver,
        private readonly AiUsageLedgerService $ledgerService,
        private readonly AiResetBankWindowSettlement $windowSettlement,
    ) {}

    public function isSchemaReady(): bool
    {
        return AiSubscriptionSchema::isReady()
            && Schema::hasTable('ai_reset_banks')
            && Schema::hasTable('ai_reset_tickets')
            && Schema::hasTable('ai_reset_bank_events')
            && Schema::hasColumn('ai_reset_banks', 'adjustment_debt_tokens')
            && Schema::hasColumns('ai_usage_ledgers', ['bank_settled_at', 'bank_source_limit', 'bank_credit_ceiling', 'bank_credited_tokens']);
    }

    public function lowestActiveWindowType(array $entitlement): ?string
    {
        return AiResetBankWindowSettlement::sourceWindow(
            $entitlement['weekly_token_limit'] ?? null,
            $entitlement['monthly_token_limit'] ?? null,
            (bool) ($entitlement['bypass_limits'] ?? false),
        );
    }

    public function limitForWindow(array $entitlement, string $windowType): ?int
    {
        $limit = match ($windowType) {
            AiUsageLedgerService::PERIOD_FIVE_HOUR => $entitlement['five_hour_token_limit'] ?? null,
            AiUsageLedgerService::PERIOD_WEEKLY => $entitlement['weekly_token_limit'] ?? null,
            AiUsageLedgerService::PERIOD_MONTHLY => $entitlement['monthly_token_limit'] ?? ($entitlement['cycle_token_limit'] ?? null),
            default => null,
        };

        return $limit !== null ? max(0, (int) $limit) : null;
    }

    private function isGatedWindow(array $entitlement, string $windowType): bool
    {
        if ($windowType === AiUsageLedgerService::PERIOD_MONTHLY && ($entitlement['weekly_token_limit'] ?? null) !== null) {
            return false;
        }

        $limit = $this->limitForWindow($entitlement, $windowType);

        return $limit !== null && $limit > 0;
    }

    public function maxBankCapacity(array $entitlement): int
    {
        $monthly = $this->limitForWindow($entitlement, AiUsageLedgerService::PERIOD_MONTHLY);
        if ($monthly !== null && $monthly > 0) {
            return $monthly;
        }

        $weekly = $this->limitForWindow($entitlement, AiUsageLedgerService::PERIOD_WEEKLY);
        if ($weekly !== null && $weekly > 0) {
            return $weekly;
        }

        $fiveHour = $this->limitForWindow($entitlement, AiUsageLedgerService::PERIOD_FIVE_HOUR);

        return $fiveHour !== null && $fiveHour > 0 ? $fiveHour : 0;
    }

    public function settleForUser(User $user, ?array $entitlement = null): ?AiResetBank
    {
        if (! $this->isSchemaReady()) {
            return null;
        }

        $entitlement ??= $this->entitlementResolver->summaryFor($user);

        AiResetBank::query()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'balance_tokens' => 0,
                'last_settled_at' => Carbon::now(),
            ]
        );

        return DB::transaction(function () use ($user, $entitlement): AiResetBank {
            $now = Carbon::now();
            $bank = AiResetBank::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->firstOrFail();

            $cap = $this->maxBankCapacity($entitlement);

            // 1. Expire overdue available tickets and return 20% to the reset bank.
            $overdueTickets = AiResetTicket::query()
                ->where('user_id', $user->id)
                ->where('status', 'available')
                ->where('expires_at', '<=', $now)
                ->lockForUpdate()
                ->get();

            foreach ($overdueTickets as $ticket) {
                $refund = (int) floor($ticket->token_cost * self::EXPIRED_TICKET_REFUND_RATIO);
                $actualRefund = $bank->applyTokenDelta($refund, $cap);

                $ticket->status = 'expired';
                $ticket->expired_at = $now;
                $ticket->refunded_tokens = $actualRefund;
                $ticket->save();

                AiResetBankEvent::query()->create([
                    'user_id' => $user->id,
                    'event_type' => 'reset_expired',
                    'window_type' => $ticket->window_type,
                    'tokens_delta' => $actualRefund,
                    'ticket_id' => $ticket->id,
                    'meta' => ['refund_ratio' => self::EXPIRED_TICKET_REFUND_RATIO],
                    'created_at' => $now,
                ]);
            }

            // 2. Settle naturally expired source windows (weekly on Plus/Pro, monthly on Free).
            $sourceType = $this->lowestActiveWindowType($entitlement);
            $anchor = ($bank->last_settled_at ?? $bank->created_at ?? $now)->copy();

            $anchor = $this->windowSettlement->settle($bank, $cap, $entitlement, $now, $anchor);

            // 3. Settle complete idle cycles without a usage ledger.
            if ($sourceType !== null && isset(self::CYCLE_DAYS[$sourceType])) {
                if (isset($entitlement['starts_at'])) {
                    $anchor = $anchor->max(Carbon::parse($entitlement['starts_at']));
                } elseif (($entitlement['source'] ?? 'free') !== 'free') {
                    $anchor = $anchor->max($now);
                }
                $limit = $this->limitForWindow($entitlement, $sourceType);
                $cycleDays = self::CYCLE_DAYS[$sourceType];
                $cycleSeconds = $cycleDays * 86400;

                if ($limit !== null && $limit > 0) {
                    $hasActiveSourceLedger = AiUsageLedger::query()
                        ->where('user_id', $user->id)
                        ->where('period_type', $sourceType)
                        ->where('window_ends_at', '>', $now)
                        ->exists();

                    if (! $hasActiveSourceLedger && $anchor->lt($now)) {
                        $elapsedSeconds = $anchor->diffInSeconds($now);
                        $totalCycles = (int) floor($elapsedSeconds / $cycleSeconds);
                        $idleCycles = min(4, $totalCycles);

                        if ($idleCycles > 0) {
                            $idleBanked = (int) floor($limit * self::IDLE_CAPTURE_RATIO) * $idleCycles;
                            $actualAdded = $bank->applyTokenDelta($idleBanked, $cap);

                            if ($actualAdded > 0) {
                                AiResetBankEvent::query()->create([
                                    'user_id' => $user->id,
                                    'event_type' => 'banked',
                                    'window_type' => $sourceType,
                                    'tokens_delta' => $actualAdded,
                                    'meta' => [
                                        'idle_fresh' => true,
                                        'cycles' => $idleCycles,
                                        'capture_ratio' => self::IDLE_CAPTURE_RATIO,
                                    ],
                                    'created_at' => $now,
                                ]);
                            }

                            $anchor = $anchor->copy()->addDays($totalCycles * $cycleDays);
                        }
                    }
                }
            }

            $bank->last_settled_at = $anchor;
            $bank->save();

            return $bank;
        });
    }

    /**
     * Gift free reset tickets (5-hour / weekly only) to users for manual activation.
     *
     * @param  iterable<int, User>  $users
     * @param  list<string>  $windowTypes
     * @return array{users_gifted: int, tickets_created: int, users_skipped: int}
     */
    public function giftTicketsForUsers(iterable $users, array $windowTypes, ?int $actorId = null): array
    {
        $allowedWindows = [
            AiUsageLedgerService::PERIOD_FIVE_HOUR,
            AiUsageLedgerService::PERIOD_WEEKLY,
        ];
        $normalizedWindows = array_values(array_intersect(
            $allowedWindows,
            array_values(array_unique(array_map('strval', $windowTypes)))
        ));

        if (! $this->isSchemaReady() || $normalizedWindows === []) {
            return [
                'users_gifted' => 0,
                'tickets_created' => 0,
                'users_skipped' => 0,
            ];
        }

        return DB::transaction(function () use ($users, $normalizedWindows, $actorId): array {
            $now = Carbon::now();
            $usersGifted = 0;
            $ticketsCreated = 0;
            $usersSkipped = 0;

            foreach ($users as $user) {
                $entitlement = $this->entitlementResolver->summaryFor($user);
                if ((bool) ($entitlement['bypass_limits'] ?? false)) {
                    $usersSkipped++;
                    continue;
                }

                $eligibleWindows = [];
                foreach ($normalizedWindows as $type) {
                    $limit = $this->limitForWindow($entitlement, $type);
                    if ($limit !== null && $limit > 0) {
                        $eligibleWindows[] = $type;
                    }
                }

                if ($eligibleWindows === []) {
                    $usersSkipped++;
                    continue;
                }

                foreach ($eligibleWindows as $type) {
                    $ttlDays = self::TICKET_TTL_DAYS[$type];
                    $ticket = AiResetTicket::query()->create([
                        'user_id' => $user->id,
                        'window_type' => $type,
                        'token_cost' => 0,
                        'status' => 'available',
                        'claimed_at' => $now,
                        'expires_at' => $now->copy()->addDays($ttlDays),
                    ]);

                    AiResetBankEvent::query()->create([
                        'user_id' => $user->id,
                        'event_type' => 'reset_gifted',
                        'window_type' => $type,
                        'tokens_delta' => 0,
                        'ticket_id' => $ticket->id,
                        'meta' => [
                            'source' => 'endmin_gift',
                            'ttl_days' => $ttlDays,
                            'actor_id' => $actorId,
                        ],
                        'created_at' => $now,
                    ]);

                    $ticketsCreated++;
                }

                $usersGifted++;
            }

            return [
                'users_gifted' => $usersGifted,
                'tickets_created' => $ticketsCreated,
                'users_skipped' => $usersSkipped,
            ];
        });
    }

    public function claimCheckpoint(User $user, string $windowType): AiResetTicket
    {
        if (! isset(self::TICKET_TTL_DAYS[$windowType])) {
            throw new DomainException('Jenis checkpoint reset tidak valid.');
        }

        if (! $this->isSchemaReady()) {
            throw new DomainException('Fitur Bank Reset belum siap.');
        }

        $entitlement = $this->entitlementResolver->summaryFor($user);
        if ((bool) ($entitlement['bypass_limits'] ?? false)) {
            throw new DomainException('Akun bypass tidak memerlukan tiket reset.');
        }

        $cost = $this->limitForWindow($entitlement, $windowType);
        if (! $this->isGatedWindow($entitlement, $windowType) || $cost === null || $cost <= 0) {
            throw new DomainException('Checkpoint reset ini tidak tersedia pada paket aktif Anda.');
        }

        return DB::transaction(function () use ($user, $windowType, $cost, $entitlement): AiResetTicket {
            $now = Carbon::now();
            $bank = $this->settleForUser($user, $entitlement);

            if ($windowType === AiUsageLedgerService::PERIOD_FIVE_HOUR) {
                $nextAt = $this->nextFiveHourClaimAt($user->id, $now);
                if ($nextAt !== null) {
                    throw new DomainException(
                        'Tiket Reset 5 Jam maksimal diklaim 1× per 7 hari. Tersedia lagi '.$nextAt->timezone('Asia/Jakarta')->format('d M Y H:i').' WIB.'
                    );
                }
            }

            if ($bank->balance_tokens < $cost) {
                throw new DomainException('Saldo Bank Reset belum mencukupi untuk klaim checkpoint ini.');
            }

            $bank->balance_tokens -= $cost;
            $bank->save();

            $ttlDays = self::TICKET_TTL_DAYS[$windowType];
            $ticket = AiResetTicket::query()->create([
                'user_id' => $user->id,
                'window_type' => $windowType,
                'token_cost' => $cost,
                'status' => 'available',
                'claimed_at' => $now,
                'expires_at' => $now->copy()->addDays($ttlDays),
            ]);

            AiResetBankEvent::query()->create([
                'user_id' => $user->id,
                'event_type' => 'reset_received',
                'window_type' => $windowType,
                'tokens_delta' => -$cost,
                'ticket_id' => $ticket->id,
                'meta' => ['ttl_days' => $ttlDays],
                'created_at' => $now,
            ]);

            return $ticket;
        });
    }

    public function useTicket(User $user, string $windowType): AiResetTicket
    {
        if (! isset(self::TICKET_TTL_DAYS[$windowType])) {
            throw new DomainException('Jenis tiket reset tidak valid.');
        }

        if (! $this->isSchemaReady()) {
            throw new DomainException('Fitur Bank Reset belum siap.');
        }

        return DB::transaction(function () use ($user, $windowType): AiResetTicket {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $this->settleForUser($user);
            $resolved = $this->entitlementResolver->resolve($user);
            $entitlement = $this->entitlementResolver->summaryFor($user);

            if ((bool) ($entitlement['bypass_limits'] ?? false)) {
                throw new DomainException('Akun bypass tidak memerlukan tiket reset.');
            }

            $currentLimit = $this->limitForWindow($entitlement, $windowType);
            if (! $this->isGatedWindow($entitlement, $windowType) || $currentLimit === null || $currentLimit <= 0) {
                throw new DomainException('Jendela kuota ini tidak aktif pada paket Anda.');
            }

            $activeLedger = $this->ledgerService->findActiveWindow(
                $user->id,
                $windowType,
                $resolved->windowScopePrefix,
                lock: true
            );

            if ($activeLedger === null || (int) $activeLedger->total_tokens <= 0) {
                throw new DomainException('Kuota jendela ini masih 100%, belum perlu di-reset.');
            }

            $now = Carbon::now();
            $ticket = AiResetTicket::query()
                ->where('user_id', $user->id)
                ->where('window_type', $windowType)
                ->where('status', 'available')
                ->where('expires_at', '>', $now)
                ->where(function ($query) use ($currentLimit): void {
                    $query->where('token_cost', 0)
                        ->orWhere('token_cost', '>=', $currentLimit);
                })
                ->orderBy('expires_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($ticket === null) {
                $hasLowerTierTicket = AiResetTicket::query()
                    ->where('user_id', $user->id)
                    ->where('window_type', $windowType)
                    ->where('status', 'available')
                    ->where('expires_at', '>', $now)
                    ->exists();

                throw new DomainException(
                    $hasLowerTierTicket
                        ? 'Tiket reset tersedia berasal dari paket dengan batas kuota lebih kecil dan tidak dapat digunakan pada paket aktif Anda.'
                        : 'Tidak ada tiket reset tersedia untuk jendela ini.'
                );
            }

            $affected = $this->ledgerService->resetActiveWindowsForUsers([$user->id], [$windowType]);
            if ($affected <= 0) {
                throw new DomainException('Kuota jendela ini masih 100%, belum perlu di-reset.');
            }

            $ticket->status = 'used';
            $ticket->used_at = $now;
            $ticket->save();

            AiResetBankEvent::query()->create([
                'user_id' => $user->id,
                'event_type' => 'reset_used',
                'window_type' => $windowType,
                'tokens_delta' => 0,
                'ticket_id' => $ticket->id,
                'created_at' => $now,
            ]);

            return $ticket;
        });
    }

    public function summaryFor(User $user, array $entitlement): array
    {
        if (! $this->isSchemaReady() || (bool) ($entitlement['bypass_limits'] ?? false)) {
            return [
                'enabled' => false,
                'source_window_label' => null,
                'cap_pct' => 0,
                'checkpoints' => [],
                'highest_claimable' => null,
                'next_checkpoint' => null,
                'five_hour_cooldown_label' => null,
                'available_total' => 0,
                'available_tickets' => [],
                'history' => [],
            ];
        }

        $bank = $this->settleForUser($user, $entitlement);
        $balance = (int) ($bank?->balance_tokens ?? 0);
        $cap = $this->maxBankCapacity($entitlement);
        $lowestType = $this->lowestActiveWindowType($entitlement);

        $windowMeta = [
            AiUsageLedgerService::PERIOD_FIVE_HOUR => [
                'label' => '5 Jam',
                'title' => 'Reset 5 Jam',
                'ttl_label' => 'Berlaku 7 hari',
                'used' => (int) ($entitlement['five_hour_tokens_used'] ?? 0),
            ],
            AiUsageLedgerService::PERIOD_WEEKLY => [
                'label' => 'Mingguan',
                'title' => 'Reset Mingguan',
                'ttl_label' => 'Berlaku 1 bulan',
                'used' => (int) ($entitlement['weekly_tokens_used'] ?? 0),
            ],
            AiUsageLedgerService::PERIOD_MONTHLY => [
                'label' => 'Bulanan',
                'title' => 'Reset Bulanan',
                'ttl_label' => 'Berlaku 3 bulan',
                'used' => (int) ($entitlement['monthly_tokens_used'] ?? 0),
            ],
        ];

        $availableRows = AiResetTicket::query()
            ->where('user_id', $user->id)
            ->where('status', 'available')
            ->where('expires_at', '>', Carbon::now())
            ->orderBy('expires_at')
            ->orderBy('id')
            ->get();

        $availableCountByType = $availableRows->countBy('window_type');

        $checkpoints = [];
        $prevLimit = 0;
        $highestClaimable = null;
        $nextCheckpoint = null;
        $fiveHourCooldownAt = $this->nextFiveHourClaimAt($user->id, Carbon::now());
        $fiveHourCooldownLabel = $fiveHourCooldownAt
            ? $fiveHourCooldownAt->timezone('Asia/Jakarta')->format('d M Y H:i').' WIB'
            : null;

        foreach ($windowMeta as $type => $meta) {
            if (! $this->isGatedWindow($entitlement, $type)) {
                continue;
            }
            $limit = $this->limitForWindow($entitlement, $type);
            if ($limit === null || $limit <= 0) {
                continue;
            }

            $progressPct = min(100, (int) floor(($balance / $limit) * 100));
            $segmentSpan = max(1, $limit - $prevLimit);
            if ($balance >= $limit) {
                $segmentFillPct = 100;
            } elseif ($balance <= $prevLimit) {
                $segmentFillPct = 0;
            } else {
                $segmentFillPct = (int) floor((($balance - $prevLimit) / $segmentSpan) * 100);
            }

            $isFiveHourOnCooldown = $type === AiUsageLedgerService::PERIOD_FIVE_HOUR && $fiveHourCooldownAt !== null;
            $canClaim = $balance >= $limit && ! $isFiveHourOnCooldown;

            $item = [
                'window_type' => $type,
                'label' => $meta['label'],
                'title' => $meta['title'],
                'ttl_label' => $meta['ttl_label'],
                'progress_pct' => $progressPct,
                'segment_fill_pct' => $segmentFillPct,
                'reached' => $balance >= $limit,
                'can_claim' => $canClaim,
                'cooldown_until_label' => $isFiveHourOnCooldown ? $fiveHourCooldownLabel : null,
                'available_count' => (int) ($availableCountByType[$type] ?? 0),
            ];

            $checkpoints[] = $item;
            $prevLimit = $limit;

            if ($canClaim) {
                $highestClaimable = $item;
            } elseif ($nextCheckpoint === null && $balance < $limit) {
                $nextCheckpoint = $item;
            }
        }

        $availableTickets = $availableRows->map(function (AiResetTicket $ticket) use ($windowMeta, $entitlement): array {
            $meta = $windowMeta[$ticket->window_type] ?? ['label' => $ticket->window_type, 'title' => 'Reset', 'used' => 0];
            $expiresAt = $ticket->expires_at->timezone('Asia/Jakarta');
            $ticketLimit = $this->limitForWindow($entitlement, $ticket->window_type);
            $tierEligible = $this->isGatedWindow($entitlement, $ticket->window_type)
                && ((int) $ticket->token_cost === 0 || ($ticketLimit !== null && (int) $ticket->token_cost >= $ticketLimit));

            return [
                'id' => $ticket->id,
                'window_type' => $ticket->window_type,
                'label' => $meta['label'],
                'title' => $meta['title'],
                'expires_at_label' => $expiresAt->format('d M Y H:i').' WIB',
                'can_use' => $meta['used'] > 0 && $tierEligible,
                'is_gift' => (int) $ticket->token_cost === 0,
            ];
        })->values()->all();

        $history = AiResetBankEvent::query()
            ->where('user_id', $user->id)
            ->whereIn('event_type', ['reset_used', 'reset_received', 'reset_gifted', 'reset_expired'])
            ->where('created_at', '>=', Carbon::now()->subDays(30))
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(function (AiResetBankEvent $event) use ($windowMeta): array {
                $windowLabel = $windowMeta[$event->window_type]['label'] ?? null;
                $eventTitle = match ($event->event_type) {
                    'reset_used' => 'Reset digunakan',
                    'reset_received' => 'Reset diterima',
                    'reset_gifted' => 'Gift reset diterima',
                    'reset_expired' => $event->tokens_delta > 0
                        ? 'Reset kedaluwarsa (20% kembali ke bank)'
                        : 'Reset kedaluwarsa',
                    default => 'Aktivitas reset',
                };
                $ts = $event->created_at->timezone('Asia/Jakarta');

                return [
                    'title' => $eventTitle,
                    'window_label' => $windowLabel,
                    'date_label' => $ts->format('M d'),
                    'time_label' => $ts->format('H:i').' WIB',
                ];
            })->values()->all();

        return [
            'enabled' => $checkpoints !== [],
            'source_window_label' => $lowestType !== null ? ($windowMeta[$lowestType]['label'] ?? null) : null,
            'cap_pct' => $cap > 0 ? min(100, (int) floor(($balance / $cap) * 100)) : 0,
            'checkpoints' => $checkpoints,
            'highest_claimable' => $highestClaimable,
            'next_checkpoint' => $nextCheckpoint,
            'five_hour_cooldown_label' => $fiveHourCooldownLabel,
            'available_total' => count($availableTickets),
            'available_tickets' => $availableTickets,
            'history' => $history,
        ];
    }

    private function nextFiveHourClaimAt(int $userId, Carbon $now): ?Carbon
    {
        $cutoff = $now->copy()->subDays(self::FIVE_HOUR_CLAIM_COOLDOWN_DAYS);
        $latest = AiResetTicket::query()
            ->where('user_id', $userId)
            ->where('window_type', AiUsageLedgerService::PERIOD_FIVE_HOUR)
            ->where('token_cost', '>', 0)
            ->where('claimed_at', '>', $cutoff)
            ->latest('claimed_at')
            ->latest('id')
            ->first();

        if ($latest === null || $latest->claimed_at === null) {
            return null;
        }

        return $latest->claimed_at->copy()->addDays(self::FIVE_HOUR_CLAIM_COOLDOWN_DAYS);
    }
}
