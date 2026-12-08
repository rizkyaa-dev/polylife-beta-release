<?php

namespace App\Http\Controllers\Endmin;

use App\Http\Controllers\Controller;
use App\Models\AffiliationTemplate;
use App\Models\AiAffiliationEntitlement;
use App\Models\AiPaymentTransaction;
use App\Models\AiPlan;
use App\Models\AiRoleEntitlement;
use App\Models\AiUsageLedger;
use App\Models\User;
use App\Models\UserAiSubscription;
use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Enums\ThinkingEffort;
use App\Services\Ai\Subscription\AiEntitlementResolver;
use App\Services\Ai\Subscription\AiResetBankService;
use App\Services\Ai\Subscription\AiSubscriptionSchema;
use App\Services\Ai\Subscription\AiUsageLedgerService;
use App\Support\Endmin\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AiSubscriptionController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless(AiSubscriptionSchema::isReady(), 503, 'Tabel langganan AI belum dimigrasi. Jalankan php artisan migrate.');
        AiPlan::ensureDefaults();

        $plans = AiPlan::query()->orderBy('sort_order')->orderBy('id')->get();
        $roleRules = AiRoleEntitlement::query()->with('plan')->get()->keyBy('role_key');
        $affiliationRules = AiAffiliationEntitlement::query()
            ->with(['affiliationTemplate', 'plan'])
            ->orderByDesc('id')
            ->get();
        $affiliationTemplates = AffiliationTemplate::query()
            ->where('is_active', true)
            ->whereNull('merged_into_id')
            ->orderBy('affiliation_name')
            ->orderBy('affiliation_type')
            ->get();

        $now = now();
        $userFilters = $this->extractUserFilters($request);
        $usersPaginator = $this->buildUserDirectoryQuery($userFilters)
            ->orderByRaw(
                'CASE COALESCE(users.is_admin, 0) WHEN '.User::ADMIN_LEVEL_USER.' THEN 0 WHEN '.User::ADMIN_LEVEL_ADMIN.' THEN 1 ELSE 2 END ASC'
            )
            ->orderByRaw(
                "COALESCE((
                    SELECT MIN(CASE ap.code WHEN 'pro' THEN 1 WHEN 'plus' THEN 2 ELSE 3 END)
                    FROM user_ai_subscriptions uas
                    INNER JOIN ai_plans ap ON ap.id = uas.plan_id
                    WHERE uas.user_id = users.id AND uas.status = 'active' AND uas.ends_at > ?
                ), 4) ASC",
                [$now]
            )
            ->orderByDesc('users.id')
            ->paginate($userFilters['per_page'], ['*'], 'users_page')
            ->withQueryString();

        $pageUserIds = $usersPaginator->getCollection()->pluck('id')->all();

        $activeSubsByUser = $pageUserIds === []
            ? collect()
            : UserAiSubscription::query()
                ->with('plan:id,code,name,sort_order,five_hour_token_limit,weekly_token_limit,monthly_token_limit')
                ->whereIn('user_id', $pageUserIds)
                ->where('status', 'active')
                ->where('ends_at', '>', $now)
                ->orderByDesc('id')
                ->get()
                ->unique('user_id')
                ->keyBy('user_id');

        $activeUsageByUser = $pageUserIds === []
            ? collect()
            : AiUsageLedger::query()
                ->whereIn('user_id', $pageUserIds)
                ->whereIn('period_type', [
                    AiUsageLedgerService::PERIOD_FIVE_HOUR,
                    AiUsageLedgerService::PERIOD_WEEKLY,
                    AiUsageLedgerService::PERIOD_MONTHLY,
                ])
                ->where('window_ends_at', '>', $now)
                ->orderByDesc('window_ends_at')
                ->get()
                ->groupBy('user_id')
                ->map(fn ($rows) => $rows->unique('period_type')->keyBy('period_type'));

        $activeUsageSummaryByUser = $this->buildActiveUsageSummaryByUser(
            $usersPaginator->getCollection(),
            $plans,
            $roleRules,
            $affiliationRules,
            $activeSubsByUser,
            $activeUsageByUser
        );

        $stats = [
            'active_subscriptions' => UserAiSubscription::query()->where('status', 'active')->where('ends_at', '>', $now)->count(),
            'paid_revenue_idr' => (int) AiPaymentTransaction::query()->where('status', 'paid')->sum('amount_idr'),
            'total_tokens_daily' => (int) AiUsageLedger::query()->where('period_type', 'daily')->sum('total_tokens'),
            'affiliation_rules' => AiAffiliationEntitlement::query()->where('is_active', true)->count(),
        ];

        return view('endmin.ai-subscriptions.index', [
            'plans' => $plans,
            'roleRules' => $roleRules,
            'affiliationRules' => $affiliationRules,
            'affiliationTemplates' => $affiliationTemplates,
            'usersPaginator' => $usersPaginator,
            'activeSubsByUser' => $activeSubsByUser,
            'activeUsageByUser' => $activeUsageByUser,
            'activeUsageSummaryByUser' => $activeUsageSummaryByUser,
            'userFilters' => $userFilters,
            'stats' => $stats,
            'thinkingEfforts' => ThinkingEffort::cases(),
            'responseModes' => ResponseMode::cases(),
            'sidebarView' => 'layouts.components.endmin-sidebar',
        ]);
    }

    public function updatePlan(Request $request, AiPlan $plan): RedirectResponse
    {
        $this->normalizeIntegerInputs($request, [
            'price_idr',
            'duration_days',
            'daily_chat_limit',
            'daily_token_limit',
            'cycle_token_limit',
            'five_hour_token_limit',
            'weekly_token_limit',
            'monthly_token_limit',
        ]);
        $this->normalizeDecimalInputs($request, ['input_token_weight', 'output_token_weight']);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'price_idr' => ['required', 'integer', 'min:0', 'max:100000000'],
            'duration_days' => ['required', 'integer', 'min:0', 'max:3650'],
            'daily_chat_limit' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'daily_token_limit' => ['nullable', 'integer', 'min:1000', 'max:1000000000'],
            'cycle_token_limit' => ['nullable', 'integer', 'min:1000', 'max:10000000000'],
            'five_hour_token_limit' => ['nullable', 'integer', 'min:1000', 'max:10000000000'],
            'weekly_token_limit' => ['nullable', 'integer', 'min:1000', 'max:10000000000'],
            'monthly_token_limit' => ['nullable', 'integer', 'min:1000', 'max:10000000000'],
            'input_token_weight' => ['sometimes', 'numeric', 'min:0.05', 'max:20'],
            'output_token_weight' => ['sometimes', 'numeric', 'min:0.05', 'max:20'],
            'allowed_modes' => ['required', 'array', 'min:1'],
            'allowed_modes.*' => ['required', Rule::enum(ResponseMode::class)],
            'max_thinking_effort' => ['required', Rule::enum(ThinkingEffort::class)],
            'is_active' => ['sometimes', 'boolean'],
            'is_public' => ['sometimes', 'boolean'],
        ]);

        $before = $plan->toArray();
        $isFree = $plan->code === 'free';

        $plan->update([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'price_idr' => $isFree ? 0 : (int) $validated['price_idr'],
            'duration_days' => $isFree ? 0 : (int) $validated['duration_days'],
            'daily_chat_limit' => $validated['daily_chat_limit'] ?? null,
            'daily_token_limit' => $validated['daily_token_limit'] ?? null,
            'cycle_token_limit' => $validated['cycle_token_limit'] ?? null,
            'five_hour_token_limit' => $validated['five_hour_token_limit'] ?? null,
            'weekly_token_limit' => $validated['weekly_token_limit'] ?? null,
            'monthly_token_limit' => $validated['monthly_token_limit'] ?? null,
            'input_token_weight' => isset($validated['input_token_weight'])
                ? round((float) $validated['input_token_weight'], 2)
                : (float) ($plan->input_token_weight ?? 0.5),
            'output_token_weight' => isset($validated['output_token_weight'])
                ? round((float) $validated['output_token_weight'], 2)
                : (float) ($plan->output_token_weight ?? 2.0),
            'allowed_modes' => array_values(array_unique($validated['allowed_modes'])),
            'max_thinking_effort' => $validated['max_thinking_effort'],
            'is_active' => $isFree ? true : (bool) ($validated['is_active'] ?? false),
            'is_public' => $isFree ? true : (bool) ($validated['is_public'] ?? false),
        ]);

        AuditLogger::log(
            $request->user(),
            'ai_subscription',
            'update_plan',
            null,
            $before,
            $plan->fresh()->toArray(),
            ['plan_code' => $plan->code]
        );

        return back()->with('success', "Paket AI {$plan->name} berhasil diperbarui.");
    }

    public function upsertRoleEntitlement(Request $request, string $roleKey): RedirectResponse
    {
        if (! in_array($roleKey, ['super_admin', 'admin', 'user'], true)) {
            abort(404);
        }

        $this->normalizeIntegerInputs($request, [
            'custom_daily_chat_limit',
            'custom_daily_token_limit',
            'custom_cycle_token_limit',
            'custom_five_hour_token_limit',
            'custom_weekly_token_limit',
            'custom_monthly_token_limit',
        ]);

        $validated = $request->validate([
            'plan_id' => ['nullable', 'integer', Rule::exists('ai_plans', 'id')],
            'bypass_limits' => ['sometimes', 'boolean'],
            'custom_daily_chat_limit' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'custom_daily_token_limit' => ['nullable', 'integer', 'min:1000', 'max:1000000000'],
            'custom_cycle_token_limit' => ['nullable', 'integer', 'min:1000', 'max:10000000000'],
            'custom_five_hour_token_limit' => ['nullable', 'integer', 'min:1000', 'max:10000000000'],
            'custom_weekly_token_limit' => ['nullable', 'integer', 'min:1000', 'max:10000000000'],
            'custom_monthly_token_limit' => ['nullable', 'integer', 'min:1000', 'max:10000000000'],
            'allowed_modes_override' => ['nullable', 'array'],
            'allowed_modes_override.*' => [Rule::enum(ResponseMode::class)],
            'max_thinking_effort_override' => ['nullable', Rule::enum(ThinkingEffort::class)],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $existing = AiRoleEntitlement::query()->where('role_key', $roleKey)->first();
        $before = $existing?->toArray() ?? [];

        $record = AiRoleEntitlement::query()->updateOrCreate(
            ['role_key' => $roleKey],
            [
                'plan_id' => $validated['plan_id'] ?? null,
                'bypass_limits' => (bool) ($validated['bypass_limits'] ?? false),
                'custom_daily_chat_limit' => $validated['custom_daily_chat_limit'] ?? null,
                'custom_daily_token_limit' => $validated['custom_daily_token_limit'] ?? null,
                'custom_cycle_token_limit' => $validated['custom_cycle_token_limit'] ?? null,
                'custom_five_hour_token_limit' => $validated['custom_five_hour_token_limit'] ?? null,
                'custom_weekly_token_limit' => $validated['custom_weekly_token_limit'] ?? null,
                'custom_monthly_token_limit' => $validated['custom_monthly_token_limit'] ?? null,
                'allowed_modes_override' => ! empty($validated['allowed_modes_override'])
                    ? array_values(array_unique($validated['allowed_modes_override']))
                    : null,
                'max_thinking_effort_override' => ($validated['max_thinking_effort_override'] ?? null) ?: null,
                'is_active' => (bool) ($validated['is_active'] ?? false),
                'updated_by' => $request->user()->id,
                'notes' => $validated['notes'] ?? null,
            ]
        );

        AuditLogger::log(
            $request->user(),
            'ai_subscription',
            'upsert_role_entitlement',
            null,
            $before,
            $record->toArray(),
            ['role_key' => $roleKey]
        );

        return back()->with('success', "Aturan AI untuk role {$roleKey} disimpan.");
    }

    public function upsertAffiliationEntitlement(Request $request): RedirectResponse
    {
        $this->normalizeIntegerInputs($request, [
            'custom_daily_chat_limit',
            'custom_daily_token_limit',
            'custom_cycle_token_limit',
            'custom_five_hour_token_limit',
            'custom_weekly_token_limit',
            'custom_monthly_token_limit',
        ]);

        $validated = $request->validate([
            'affiliation_template_id' => ['required', 'integer', Rule::exists('affiliation_templates', 'id')],
            'plan_id' => ['required', 'integer', Rule::exists('ai_plans', 'id')],
            'bypass_limits' => ['sometimes', 'boolean'],
            'custom_daily_chat_limit' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'custom_daily_token_limit' => ['nullable', 'integer', 'min:1000', 'max:1000000000'],
            'custom_cycle_token_limit' => ['nullable', 'integer', 'min:1000', 'max:10000000000'],
            'custom_five_hour_token_limit' => ['nullable', 'integer', 'min:1000', 'max:10000000000'],
            'custom_weekly_token_limit' => ['nullable', 'integer', 'min:1000', 'max:10000000000'],
            'custom_monthly_token_limit' => ['nullable', 'integer', 'min:1000', 'max:10000000000'],
            'allowed_modes_override' => ['nullable', 'array'],
            'allowed_modes_override.*' => [Rule::enum(ResponseMode::class)],
            'max_thinking_effort_override' => ['nullable', Rule::enum(ThinkingEffort::class)],
            'is_active' => ['sometimes', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $existing = AiAffiliationEntitlement::query()
            ->where('affiliation_template_id', $validated['affiliation_template_id'])
            ->first();
        $before = $existing?->toArray() ?? [];

        $record = AiAffiliationEntitlement::query()->updateOrCreate(
            ['affiliation_template_id' => (int) $validated['affiliation_template_id']],
            [
                'plan_id' => (int) $validated['plan_id'],
                'bypass_limits' => (bool) ($validated['bypass_limits'] ?? false),
                'custom_daily_chat_limit' => $validated['custom_daily_chat_limit'] ?? null,
                'custom_daily_token_limit' => $validated['custom_daily_token_limit'] ?? null,
                'custom_cycle_token_limit' => $validated['custom_cycle_token_limit'] ?? null,
                'custom_five_hour_token_limit' => $validated['custom_five_hour_token_limit'] ?? null,
                'custom_weekly_token_limit' => $validated['custom_weekly_token_limit'] ?? null,
                'custom_monthly_token_limit' => $validated['custom_monthly_token_limit'] ?? null,
                'allowed_modes_override' => ! empty($validated['allowed_modes_override'])
                    ? array_values(array_unique($validated['allowed_modes_override']))
                    : null,
                'max_thinking_effort_override' => ($validated['max_thinking_effort_override'] ?? null) ?: null,
                'is_active' => (bool) ($validated['is_active'] ?? true),
                'starts_at' => $validated['starts_at'] ?? null,
                'ends_at' => $validated['ends_at'] ?? null,
                'updated_by' => $request->user()->id,
                'notes' => $validated['notes'] ?? null,
            ]
        );

        AuditLogger::log(
            $request->user(),
            'ai_subscription',
            'upsert_affiliation_entitlement',
            null,
            $before,
            $record->toArray(),
            ['affiliation_template_id' => $record->affiliation_template_id]
        );

        return back()->with('success', 'Aturan akses AI untuk afiliasi terverifikasi berhasil disimpan.');
    }

    public function destroyAffiliationEntitlement(Request $request, AiAffiliationEntitlement $affiliationEntitlement): RedirectResponse
    {
        $before = $affiliationEntitlement->toArray();
        $affiliationEntitlement->delete();

        AuditLogger::log(
            $request->user(),
            'ai_subscription',
            'delete_affiliation_entitlement',
            null,
            $before,
            []
        );

        return back()->with('success', 'Aturan afiliasi AI dihapus.');
    }

    public function grantUserSubscription(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'user_identifier' => ['required', 'string', 'max:255'],
            'plan_id' => ['required', 'integer', Rule::exists('ai_plans', 'id')],
            'duration_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $identifier = trim($validated['user_identifier']);
        $targetUser = is_numeric($identifier)
            ? User::query()->find((int) $identifier)
            : User::query()->where('email', $identifier)->first();

        if ($targetUser === null) {
            return back()->withErrors(['user_identifier' => 'User dengan email atau ID tersebut tidak ditemukan.'])->withInput();
        }

        $plan = AiPlan::query()->findOrFail((int) $validated['plan_id']);
        $durationDays = (int) $validated['duration_days'];
        $notes = trim((string) ($validated['notes'] ?? '')) ?: 'Diberikan oleh Super Admin';

        $subscription = DB::transaction(function () use ($targetUser, $plan, $durationDays, $request, $notes): UserAiSubscription {
            $now = now();

            UserAiSubscription::query()
                ->where('user_id', $targetUser->id)
                ->where('status', 'active')
                ->where('ends_at', '>', $now)
                ->update([
                    'status' => 'superseded',
                    'updated_at' => $now,
                ]);

            $transaction = AiPaymentTransaction::query()->create([
                'order_id' => $this->buildGiftOrderId($targetUser->id, $now),
                'user_id' => $targetUser->id,
                'plan_id' => $plan->id,
                'provider' => 'endmin_gift',
                'amount_idr' => 0,
                'status' => 'paid',
                'payment_type' => 'gift',
                'paid_at' => $now,
                'raw_notification' => [
                    'source' => 'endmin_grant',
                    'granted_by' => $request->user()->id,
                    'duration_days' => $durationDays,
                    'notes' => $notes,
                ],
            ]);

            return UserAiSubscription::query()->create([
                'user_id' => $targetUser->id,
                'plan_id' => $plan->id,
                'status' => 'active',
                'source' => 'endmin_grant',
                'starts_at' => $now,
                'ends_at' => $now->copy()->addDays($durationDays),
                'token_limit_snapshot' => $plan->cycle_token_limit,
                'daily_chat_limit_snapshot' => $plan->daily_chat_limit,
                'daily_token_limit_snapshot' => $plan->daily_token_limit,
                'five_hour_token_limit_snapshot' => $plan->five_hour_token_limit,
                'weekly_token_limit_snapshot' => $plan->weekly_token_limit,
                'monthly_token_limit_snapshot' => $plan->monthly_token_limit,
                'payment_transaction_id' => $transaction->id,
                'granted_by' => $request->user()->id,
                'notes' => $notes,
            ]);
        });

        AuditLogger::log(
            $request->user(),
            'ai_subscription',
            'grant_user_subscription',
            $targetUser,
            [],
            $subscription->toArray()
        );

        return back()->with('success', "Paket {$plan->name} ({$durationDays} hari) berhasil diaktifkan untuk {$targetUser->email}.");
    }

    public function revokeUserSubscription(Request $request, UserAiSubscription $subscription): RedirectResponse
    {
        $before = $subscription->toArray();
        $subscription->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
        ]);

        AuditLogger::log(
            $request->user(),
            'ai_subscription',
            'revoke_user_subscription',
            $subscription->user,
            $before,
            $subscription->fresh()->toArray()
        );

        return back()->with('success', 'Langganan AI pengguna berhasil dicabut.');
    }

    public function resetUserQuota(Request $request, User $user, AiUsageLedgerService $ledgerService): RedirectResponse
    {
        $validated = $request->validate([
            'window' => ['nullable', Rule::in(['all', 'five_hour', 'weekly', 'monthly'])],
        ]);

        $window = $validated['window'] ?? 'all';
        $periodTypes = $this->resolveResetPeriodTypes($window);
        $affected = $ledgerService->resetActiveWindowsForUsers([$user->id], $periodTypes);

        AuditLogger::log(
            $request->user(),
            'ai_subscription',
            'reset_user_quota',
            $user,
            [],
            [
                'window' => $window,
                'affected_ledgers' => $affected,
            ]
        );

        $windowLabel = $this->resetWindowLabel($window);

        return back()->with('success', "Kuota AI ({$windowLabel}) untuk {$user->email} berhasil direset ke 100%.");
    }

    public function bulkResetQuota(
        Request $request,
        AiUsageLedgerService $ledgerService,
        AiEntitlementResolver $entitlementResolver
    ): RedirectResponse {
        $validated = $request->validate([
            'target_scope' => ['required', Rule::in(['selected', 'filtered'])],
            'user_ids' => ['required_if:target_scope,selected', 'array', 'min:1', 'max:200'],
            'user_ids.*' => ['integer', Rule::exists('users', 'id')],
            'window' => ['nullable', Rule::in(['auto', 'all', 'five_hour', 'weekly', 'monthly'])],
        ]);

        $scope = $validated['target_scope'];
        $window = $validated['window'] ?? 'auto';
        $filters = $scope === 'filtered' ? $this->extractUserFilters($request) : [];

        $usersCount = 0;
        $affectedLedgers = 0;

        $resetBatch = function (array $ids) use (
            $window,
            $ledgerService,
            $entitlementResolver,
            &$usersCount,
            &$affectedLedgers
        ): void {
            if ($ids === []) {
                return;
            }

            $usersCount += count($ids);

            if ($window !== 'auto') {
                $periodTypes = $this->resolveResetPeriodTypes($window);
                $affectedLedgers += $ledgerService->resetActiveWindowsForUsers($ids, $periodTypes);

                return;
            }

            $users = User::query()->whereIn('id', $ids)->get();
            $weeklyPlanIds = [];
            $monthlyOnlyIds = [];

            foreach ($users as $targetUser) {
                $summary = $entitlementResolver->summaryFor($targetUser);
                $hasWeeklyOrFiveHour = ($summary['weekly_token_limit'] ?? null) !== null
                    || ($summary['five_hour_token_limit'] ?? null) !== null;

                if ($hasWeeklyOrFiveHour) {
                    $weeklyPlanIds[] = $targetUser->id;
                } else {
                    $monthlyOnlyIds[] = $targetUser->id;
                }
            }

            if ($weeklyPlanIds !== []) {
                $affectedLedgers += $ledgerService->resetActiveWindowsForUsers($weeklyPlanIds, [
                    AiUsageLedgerService::PERIOD_FIVE_HOUR,
                    AiUsageLedgerService::PERIOD_WEEKLY,
                ]);
            }

            if ($monthlyOnlyIds !== []) {
                $affectedLedgers += $ledgerService->resetActiveWindowsForUsers($monthlyOnlyIds, [
                    AiUsageLedgerService::PERIOD_MONTHLY,
                ]);
            }
        };

        if ($scope === 'selected') {
            $ids = array_values(array_unique(array_map('intval', $validated['user_ids'])));
            $resetBatch($ids);
        } else {
            $this->buildUserDirectoryQuery($filters)
                ->select('id')
                ->chunkById(200, function ($chunk) use ($resetBatch): void {
                    $resetBatch($chunk->pluck('id')->all());
                });
        }

        if ($usersCount === 0) {
            return back()->withErrors(['bulk' => 'Tidak ada pengguna yang cocok untuk direset kuotanya.']);
        }

        AuditLogger::log(
            $request->user(),
            'ai_subscription',
            'bulk_reset_quota',
            null,
            [],
            [
                'target_scope' => $scope,
                'window' => $window,
                'users_count' => $usersCount,
                'affected_ledgers' => $affectedLedgers,
            ],
            ['filters' => $filters]
        );

        $windowLabel = $this->resetWindowLabel($window);

        return back()->with('success', "Kuota AI ({$windowLabel}) berhasil direset ke 100% untuk {$usersCount} pengguna ({$affectedLedgers} jendela aktif diperbarui).");
    }

    public function bulkGiftReset(Request $request, AiResetBankService $resetBankService): RedirectResponse
    {
        $validated = $request->validate([
            'target_scope' => ['required', Rule::in(['selected', 'filtered'])],
            'user_ids' => ['required_if:target_scope,selected', 'array', 'min:1', 'max:200'],
            'user_ids.*' => ['integer', Rule::exists('users', 'id')],
            'window' => ['required', Rule::in(['both', 'five_hour', 'weekly'])],
        ]);

        $scope = $validated['target_scope'];
        $window = $validated['window'];
        $windowTypes = match ($window) {
            AiUsageLedgerService::PERIOD_FIVE_HOUR => [AiUsageLedgerService::PERIOD_FIVE_HOUR],
            AiUsageLedgerService::PERIOD_WEEKLY => [AiUsageLedgerService::PERIOD_WEEKLY],
            default => [
                AiUsageLedgerService::PERIOD_FIVE_HOUR,
                AiUsageLedgerService::PERIOD_WEEKLY,
            ],
        };
        $filters = $scope === 'filtered' ? $this->extractUserFilters($request) : [];
        $actorId = $request->user()?->id;

        $usersMatched = 0;
        $usersGifted = 0;
        $ticketsCreated = 0;
        $usersSkipped = 0;

        if ($scope === 'selected') {
            $ids = array_values(array_unique(array_map('intval', $validated['user_ids'])));
            $users = User::query()->whereIn('id', $ids)->get();
            $usersMatched = $users->count();
            $result = $resetBankService->giftTicketsForUsers($users, $windowTypes, $actorId);
            $usersGifted = $result['users_gifted'];
            $ticketsCreated = $result['tickets_created'];
            $usersSkipped = $result['users_skipped'];
        } else {
            $this->buildUserDirectoryQuery($filters)
                ->select('id')
                ->chunkById(200, function ($chunk) use (
                    &$usersMatched,
                    &$usersGifted,
                    &$ticketsCreated,
                    &$usersSkipped,
                    $resetBankService,
                    $windowTypes,
                    $actorId
                ): void {
                    $ids = $chunk->pluck('id')->all();
                    $users = User::query()->whereIn('id', $ids)->get();
                    $usersMatched += $users->count();
                    $result = $resetBankService->giftTicketsForUsers($users, $windowTypes, $actorId);
                    $usersGifted += $result['users_gifted'];
                    $ticketsCreated += $result['tickets_created'];
                    $usersSkipped += $result['users_skipped'];
                });
        }

        if ($usersMatched === 0) {
            return back()->withErrors(['bulk' => 'Tidak ada pengguna yang cocok untuk diberi gift tiket reset.']);
        }

        if ($ticketsCreated === 0) {
            return back()->withErrors(['bulk' => 'Tidak ada tiket reset yang dibuat karena pengguna terpilih tidak memiliki jendela 5 Jam / Mingguan aktif (Free atau bypass).']);
        }

        AuditLogger::log(
            $request->user(),
            'ai_subscription',
            'bulk_gift_reset',
            null,
            [],
            [
                'target_scope' => $scope,
                'window' => $window,
                'users_matched' => $usersMatched,
                'users_gifted' => $usersGifted,
                'tickets_created' => $ticketsCreated,
                'users_skipped' => $usersSkipped,
            ],
            ['filters' => $filters]
        );

        $windowLabel = match ($window) {
            AiUsageLedgerService::PERIOD_FIVE_HOUR => 'Window 5 Jam',
            AiUsageLedgerService::PERIOD_WEEKLY => 'Window Mingguan',
            default => '5 Jam + Mingguan',
        };
        $skippedSuffix = $usersSkipped > 0
            ? " ({$usersSkipped} dilewati karena tanpa jendela aktif/bypass)"
            : '';

        return back()->with('success', "Gift tiket reset ({$windowLabel}) sebanyak {$ticketsCreated} tiket berhasil dikirim ke {$usersGifted} pengguna{$skippedSuffix}.");
    }

    public function bulkGiftSubscription(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'target_scope' => ['required', Rule::in(['selected', 'filtered'])],
            'user_ids' => ['required_if:target_scope,selected', 'array', 'min:1', 'max:200'],
            'user_ids.*' => ['integer', Rule::exists('users', 'id')],
            'plan_id' => ['required', 'integer', Rule::exists('ai_plans', 'id')],
            'duration_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'notes' => ['nullable', 'string', 'max:255'],
            'only_unsubscribed' => ['sometimes', 'boolean'],
        ]);

        $plan = AiPlan::query()->findOrFail((int) $validated['plan_id']);
        if ($plan->code === 'free') {
            return back()->withErrors(['plan_id' => 'Pilih paket berbayar (Plus/Pro) untuk gift paket.']);
        }

        $scope = $validated['target_scope'];
        $durationDays = (int) $validated['duration_days'];
        $onlyUnsubscribed = (bool) ($validated['only_unsubscribed'] ?? false);
        $notes = trim((string) ($validated['notes'] ?? '')) ?: 'Gift paket oleh Super Admin';
        $filters = $scope === 'filtered' ? $this->extractUserFilters($request) : [];
        $actorId = $request->user()->id;

        $giftedCount = 0;
        $skippedCount = 0;

        $processChunk = function (array $chunkIds) use (
            $plan,
            $durationDays,
            $onlyUnsubscribed,
            $notes,
            $actorId,
            &$giftedCount,
            &$skippedCount
        ): void {
            $chunkIds = array_values(array_unique(array_filter(array_map('intval', $chunkIds), static fn (int $id): bool => $id > 0)));
            if ($chunkIds === []) {
                return;
            }

            DB::transaction(function () use (
                $chunkIds,
                $plan,
                $durationDays,
                $onlyUnsubscribed,
                $notes,
                $actorId,
                &$giftedCount,
                &$skippedCount
            ): void {
                $now = now();
                $endsAt = $now->copy()->addDays($durationDays);
                $eligibleIds = $chunkIds;

                if ($onlyUnsubscribed) {
                    $activeUserIds = UserAiSubscription::query()
                        ->whereIn('user_id', $chunkIds)
                        ->where('status', 'active')
                        ->where('ends_at', '>', $now)
                        ->pluck('user_id')
                        ->all();

                    $activeMap = array_flip($activeUserIds);
                    $eligibleIds = array_values(array_filter(
                        $chunkIds,
                        static fn (int $id): bool => ! isset($activeMap[$id])
                    ));
                    $skippedCount += count($chunkIds) - count($eligibleIds);
                } else {
                    UserAiSubscription::query()
                        ->whereIn('user_id', $chunkIds)
                        ->where('status', 'active')
                        ->where('ends_at', '>', $now)
                        ->update([
                            'status' => 'superseded',
                            'updated_at' => $now,
                        ]);
                }

                if ($eligibleIds === []) {
                    return;
                }

                $orderIdByUser = [];
                $txRows = [];
                $rawPayload = json_encode([
                    'source' => 'endmin_grant',
                    'granted_by' => $actorId,
                    'duration_days' => $durationDays,
                    'notes' => $notes,
                ], JSON_THROW_ON_ERROR);

                foreach ($eligibleIds as $userId) {
                    $orderId = $this->buildGiftOrderId($userId, $now);
                    $orderIdByUser[$userId] = $orderId;
                    $txRows[] = [
                        'order_id' => $orderId,
                        'user_id' => $userId,
                        'plan_id' => $plan->id,
                        'provider' => 'endmin_gift',
                        'amount_idr' => 0,
                        'status' => 'paid',
                        'payment_type' => 'gift',
                        'paid_at' => $now,
                        'raw_notification' => $rawPayload,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                AiPaymentTransaction::query()->insert($txRows);
                $txIdByOrderId = AiPaymentTransaction::query()
                    ->whereIn('order_id', array_values($orderIdByUser))
                    ->pluck('id', 'order_id')
                    ->all();

                $rows = array_map(static fn (int $userId): array => [
                    'user_id' => $userId,
                    'plan_id' => $plan->id,
                    'status' => 'active',
                    'source' => 'endmin_grant',
                    'starts_at' => $now,
                    'ends_at' => $endsAt,
                    'token_limit_snapshot' => $plan->cycle_token_limit,
                    'daily_chat_limit_snapshot' => $plan->daily_chat_limit,
                    'daily_token_limit_snapshot' => $plan->daily_token_limit,
                    'five_hour_token_limit_snapshot' => $plan->five_hour_token_limit,
                    'weekly_token_limit_snapshot' => $plan->weekly_token_limit,
                    'monthly_token_limit_snapshot' => $plan->monthly_token_limit,
                    'payment_transaction_id' => $txIdByOrderId[$orderIdByUser[$userId]] ?? null,
                    'granted_by' => $actorId,
                    'notes' => $notes,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $eligibleIds);

                UserAiSubscription::query()->insert($rows);
                $giftedCount += count($eligibleIds);
            });
        };

        if ($scope === 'selected') {
            $ids = array_values(array_unique(array_map('intval', $validated['user_ids'])));
            foreach (array_chunk($ids, 200) as $chunkIds) {
                $processChunk($chunkIds);
            }
        } else {
            $this->buildUserDirectoryQuery($filters)
                ->select('id')
                ->chunkById(200, function ($chunk) use ($processChunk): void {
                    $processChunk($chunk->pluck('id')->all());
                });
        }

        if ($giftedCount === 0) {
            return back()->withErrors(['bulk' => 'Tidak ada pengguna yang memenuhi syarat untuk gift paket.']);
        }

        AuditLogger::log(
            $request->user(),
            'ai_subscription',
            'bulk_gift_subscription',
            null,
            [],
            [
                'target_scope' => $scope,
                'plan_code' => $plan->code,
                'duration_days' => $durationDays,
                'only_unsubscribed' => $onlyUnsubscribed,
                'gifted_count' => $giftedCount,
                'skipped_count' => $skippedCount,
            ],
            ['filters' => $filters]
        );

        $skippedSuffix = $skippedCount > 0 ? " ({$skippedCount} pengguna dilewati karena sudah berlangganan aktif)" : '';

        return back()->with('success', "Gift paket {$plan->name} ({$durationDays} hari) berhasil diberikan ke {$giftedCount} pengguna{$skippedSuffix}.");
    }

    /**
     * @return array{q: string, role: string, sub_status: string, affiliation: string, usage_state: string, per_page: int}
     */
    private function extractUserFilters(Request $request): array
    {
        $q = mb_substr(trim((string) $request->input('q', '')), 0, 100);

        $role = (string) $request->input('role', 'all');
        if (! in_array($role, ['all', 'user', 'admin', 'super_admin'], true)) {
            $role = 'all';
        }

        $subStatus = (string) $request->input('sub_status', 'all');
        if (
            ! in_array($subStatus, ['all', 'unsubscribed', 'subscribed'], true)
            && ! preg_match('/^plan:[1-9]\d*$/', $subStatus)
        ) {
            $subStatus = 'all';
        }

        $affiliation = (string) $request->input('affiliation', 'all');
        if (
            ! in_array($affiliation, ['all', 'verified', 'none'], true)
            && ! preg_match('/^[1-9]\d*$/', $affiliation)
        ) {
            $affiliation = 'all';
        }

        $usageState = (string) $request->input('usage_state', 'all');
        if (! in_array($usageState, ['all', 'has_active', 'no_active'], true)) {
            $usageState = 'all';
        }

        $perPage = (int) $request->input('per_page', 15);
        if (! in_array($perPage, [15, 25, 50], true)) {
            $perPage = 15;
        }

        return [
            'q' => $q,
            'role' => $role,
            'sub_status' => $subStatus,
            'affiliation' => $affiliation,
            'usage_state' => $usageState,
            'per_page' => $perPage,
        ];
    }

    /**
     * @param  array{q: string, role: string, sub_status: string, affiliation: string, usage_state: string, per_page: int}  $filters
     */
    private function buildUserDirectoryQuery(array $filters): Builder
    {
        $now = now();

        $query = User::query()
            ->select([
                'id',
                'name',
                'email',
                'is_admin',
                'role',
                'affiliation_template_id',
                'affiliation_status',
                'affiliation_name',
            ])
            ->with('affiliationTemplate:id,affiliation_name');

        if ($filters['q'] !== '') {
            $search = $filters['q'];
            $like = '%'.$search.'%';
            $query->where(function (Builder $sub) use ($search, $like): void {
                if (ctype_digit($search)) {
                    $sub->where('id', (int) $search)
                        ->orWhere('name', 'like', $like)
                        ->orWhere('email', 'like', $like);
                } else {
                    $sub->where('name', 'like', $like)
                        ->orWhere('email', 'like', $like);
                }
            });
        }

        if ($filters['role'] !== 'all') {
            $level = match ($filters['role']) {
                'super_admin' => User::ADMIN_LEVEL_SUPER_ADMIN,
                'admin' => User::ADMIN_LEVEL_ADMIN,
                default => User::ADMIN_LEVEL_USER,
            };
            $query->where('is_admin', $level);
        }

        if ($filters['sub_status'] === 'unsubscribed') {
            $query->whereDoesntHave('aiSubscriptions', function (Builder $sub) use ($now): void {
                $sub->where('status', 'active')->where('ends_at', '>', $now);
            });
        } elseif ($filters['sub_status'] === 'subscribed') {
            $query->whereHas('aiSubscriptions', function (Builder $sub) use ($now): void {
                $sub->where('status', 'active')->where('ends_at', '>', $now);
            });
        } elseif (str_starts_with($filters['sub_status'], 'plan:')) {
            $planId = (int) substr($filters['sub_status'], 5);
            $query->whereHas('aiSubscriptions', function (Builder $sub) use ($now, $planId): void {
                $sub->where('status', 'active')->where('ends_at', '>', $now)->where('plan_id', $planId);
            });
        }

        if ($filters['affiliation'] === 'verified') {
            $query->where('affiliation_status', 'verified')->whereNotNull('affiliation_template_id');
        } elseif ($filters['affiliation'] === 'none') {
            $query->where(function (Builder $sub): void {
                $sub->whereNull('affiliation_template_id')
                    ->orWhere('affiliation_status', '!=', 'verified')
                    ->orWhereNull('affiliation_status');
            });
        } elseif (ctype_digit($filters['affiliation'])) {
            $query->where('affiliation_status', 'verified')
                ->where('affiliation_template_id', (int) $filters['affiliation']);
        }

        if ($filters['usage_state'] === 'has_active') {
            $query->whereHas('aiUsageLedgers', function (Builder $sub) use ($now): void {
                $sub->whereIn('period_type', [
                    AiUsageLedgerService::PERIOD_FIVE_HOUR,
                    AiUsageLedgerService::PERIOD_WEEKLY,
                    AiUsageLedgerService::PERIOD_MONTHLY,
                ])
                    ->where('window_ends_at', '>', $now)
                    ->where('total_tokens', '>', 0);
            });
        } elseif ($filters['usage_state'] === 'no_active') {
            $query->whereDoesntHave('aiUsageLedgers', function (Builder $sub) use ($now): void {
                $sub->whereIn('period_type', [
                    AiUsageLedgerService::PERIOD_FIVE_HOUR,
                    AiUsageLedgerService::PERIOD_WEEKLY,
                    AiUsageLedgerService::PERIOD_MONTHLY,
                ])
                    ->where('window_ends_at', '>', $now)
                    ->where('total_tokens', '>', 0);
            });
        }

        return $query;
    }

    /**
     * @return list<string>
     */
    private function buildGiftOrderId(int $userId, Carbon $now): string
    {
        return 'PLAI-GIFT-'.$now->format('YmdHis').'-'.$userId.'-'.strtoupper(Str::random(6));
    }

    private function resolveResetPeriodTypes(string $window): array
    {
        return match ($window) {
            AiUsageLedgerService::PERIOD_FIVE_HOUR => [AiUsageLedgerService::PERIOD_FIVE_HOUR],
            AiUsageLedgerService::PERIOD_WEEKLY => [AiUsageLedgerService::PERIOD_WEEKLY],
            AiUsageLedgerService::PERIOD_MONTHLY => [AiUsageLedgerService::PERIOD_MONTHLY],
            default => [
                AiUsageLedgerService::PERIOD_FIVE_HOUR,
                AiUsageLedgerService::PERIOD_WEEKLY,
                AiUsageLedgerService::PERIOD_MONTHLY,
            ],
        };
    }

    private function resetWindowLabel(string $window): string
    {
        return match ($window) {
            'auto' => '5 Jam & Mingguan (Free: Bulanan)',
            AiUsageLedgerService::PERIOD_FIVE_HOUR => '5 Jam',
            AiUsageLedgerService::PERIOD_WEEKLY => 'Mingguan',
            AiUsageLedgerService::PERIOD_MONTHLY => 'Bulanan',
            default => 'Semua Window',
        };
    }

    /**
     * @param  list<string>  $fields
     */
    private function normalizeIntegerInputs(Request $request, array $fields): void
    {
        $normalized = [];

        foreach ($fields as $field) {
            if (! $request->has($field)) {
                continue;
            }

            $value = $request->input($field);
            if ($value === null || is_int($value)) {
                continue;
            }

            $cleaned = str_replace(['.', ' ', "\u{00A0}"], '', trim((string) $value));
            $normalized[$field] = $cleaned === '' ? null : $cleaned;
        }

        if ($normalized !== []) {
            $request->merge($normalized);
        }
    }

    /**
     * @param  list<string>  $fields
     */
    private function normalizeDecimalInputs(Request $request, array $fields): void
    {
        $normalized = [];

        foreach ($fields as $field) {
            if (! $request->has($field)) {
                continue;
            }

            $value = $request->input($field);
            if ($value === null || is_int($value) || is_float($value)) {
                continue;
            }

            $cleaned = str_replace([',', ' '], ['.', ''], trim((string) $value));
            $normalized[$field] = $cleaned === '' ? null : $cleaned;
        }

        if ($normalized !== []) {
            $request->merge($normalized);
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, User>  $users
     * @param  \Illuminate\Support\Collection<int, AiPlan>  $plans
     * @param  \Illuminate\Support\Collection<string, AiRoleEntitlement>  $roleRules
     * @param  \Illuminate\Support\Collection<int, AiAffiliationEntitlement>  $affiliationRules
     * @param  \Illuminate\Support\Collection<int, UserAiSubscription>  $activeSubsByUser
     * @param  \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<string, AiUsageLedger>>  $activeUsageByUser
     * @return array<int, array{bypass_limits: bool, has_any_usage: bool, windows: array<string, array{used: int, limit: ?int, percent: ?float, percent_label: string}>}>
     */
    private function buildActiveUsageSummaryByUser(
        $users,
        $plans,
        $roleRules,
        $affiliationRules,
        $activeSubsByUser,
        $activeUsageByUser
    ): array {
        $freePlan = $plans->firstWhere('code', 'free');
        $affRulesByTemplate = $affiliationRules->keyBy('affiliation_template_id');
        $summaries = [];

        foreach ($users as $user) {
            $candidates = [];

            $roleRule = $roleRules->get($user->roleKeyFromAdminLevel());
            if ($roleRule !== null && $roleRule->is_active) {
                $plan = $roleRule->plan ?? $freePlan;
                $candidates[] = [
                    'bypass' => (bool) $roleRule->bypass_limits,
                    'score' => ($roleRule->bypass_limits ? 1000000 : (($plan?->sort_order ?? 0) * 100)) + 30,
                    'limits' => [
                        AiUsageLedgerService::PERIOD_FIVE_HOUR => $roleRule->custom_five_hour_token_limit ?? $plan?->five_hour_token_limit,
                        AiUsageLedgerService::PERIOD_WEEKLY => $roleRule->custom_weekly_token_limit ?? $plan?->weekly_token_limit,
                        AiUsageLedgerService::PERIOD_MONTHLY => $roleRule->custom_monthly_token_limit ?? $roleRule->custom_cycle_token_limit ?? $plan?->monthly_token_limit ?? $plan?->cycle_token_limit,
                    ],
                ];
            }

            if ($user->hasVerifiedAffiliation() && $user->affiliation_template_id !== null) {
                $affRule = $affRulesByTemplate->get($user->affiliation_template_id);
                if ($affRule !== null && $affRule->isCurrentlyActive()) {
                    $plan = $affRule->plan ?? $freePlan;
                    $candidates[] = [
                        'bypass' => (bool) $affRule->bypass_limits,
                        'score' => ($affRule->bypass_limits ? 1000000 : (($plan?->sort_order ?? 0) * 100)) + 20,
                        'limits' => [
                            AiUsageLedgerService::PERIOD_FIVE_HOUR => $affRule->custom_five_hour_token_limit ?? $plan?->five_hour_token_limit,
                            AiUsageLedgerService::PERIOD_WEEKLY => $affRule->custom_weekly_token_limit ?? $plan?->weekly_token_limit,
                            AiUsageLedgerService::PERIOD_MONTHLY => $affRule->custom_monthly_token_limit ?? $affRule->custom_cycle_token_limit ?? $plan?->monthly_token_limit ?? $plan?->cycle_token_limit,
                        ],
                    ];
                }
            }

            $activeSub = $activeSubsByUser->get($user->id);
            if ($activeSub !== null && $activeSub->plan !== null) {
                $plan = $activeSub->plan;
                $candidates[] = [
                    'bypass' => false,
                    'score' => (($plan->sort_order ?? 0) * 100) + 10,
                    'limits' => [
                        AiUsageLedgerService::PERIOD_FIVE_HOUR => $activeSub->five_hour_token_limit_snapshot ?? $plan->five_hour_token_limit,
                        AiUsageLedgerService::PERIOD_WEEKLY => $activeSub->weekly_token_limit_snapshot ?? $plan->weekly_token_limit,
                        AiUsageLedgerService::PERIOD_MONTHLY => $activeSub->monthly_token_limit_snapshot ?? $activeSub->token_limit_snapshot ?? $plan->monthly_token_limit ?? $plan->cycle_token_limit,
                    ],
                ];
            }

            $bypassLimits = false;
            $effectiveLimits = [
                AiUsageLedgerService::PERIOD_FIVE_HOUR => $freePlan?->five_hour_token_limit,
                AiUsageLedgerService::PERIOD_WEEKLY => $freePlan?->weekly_token_limit,
                AiUsageLedgerService::PERIOD_MONTHLY => $freePlan?->monthly_token_limit ?? $freePlan?->cycle_token_limit,
            ];

            if ($candidates !== []) {
                foreach ($candidates as $candidate) {
                    if ($candidate['bypass']) {
                        $bypassLimits = true;
                        break;
                    }
                }

                if (! $bypassLimits) {
                    usort($candidates, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
                    $effectiveLimits = $candidates[0]['limits'];
                }
            }

            $usageWindows = $activeUsageByUser->get($user->id, collect());
            $windows = [];
            $hasAnyUsage = false;

            foreach ([
                AiUsageLedgerService::PERIOD_FIVE_HOUR,
                AiUsageLedgerService::PERIOD_WEEKLY,
                AiUsageLedgerService::PERIOD_MONTHLY,
            ] as $periodType) {
                $used = (int) ($usageWindows->get($periodType)?->total_tokens ?? 0);
                $limit = $effectiveLimits[$periodType] !== null ? (int) $effectiveLimits[$periodType] : null;
                if ($used > 0) {
                    $hasAnyUsage = true;
                }

                if ($limit === null) {
                    $percent = null;
                    $percentLabel = '∞';
                } elseif ($used <= 0 || $limit <= 0) {
                    $percent = 0.0;
                    $percentLabel = '0%';
                } else {
                    $rawPct = ($used / $limit) * 100;
                    $percent = min(100.0, $rawPct);
                    if ($rawPct > 0 && $rawPct < 1) {
                        $percentLabel = '<1%';
                    } elseif ($rawPct >= 100) {
                        $percentLabel = '100%';
                    } else {
                        $percentLabel = (int) round($rawPct).'%';
                    }
                }

                $windows[$periodType] = [
                    'used' => $used,
                    'limit' => $limit,
                    'percent' => $percent,
                    'percent_label' => $percentLabel,
                ];
            }

            $summaries[$user->id] = [
                'bypass_limits' => $bypassLimits,
                'has_any_usage' => $hasAnyUsage,
                'windows' => $windows,
            ];
        }

        return $summaries;
    }
}
