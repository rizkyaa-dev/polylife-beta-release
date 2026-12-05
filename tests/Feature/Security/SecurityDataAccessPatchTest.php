<?php

use App\Http\Controllers\Api\AuthController;
use App\Models\AffiliationBroadcast;
use App\Models\AffiliationTemplate;
use App\Models\Keuangan;
use App\Models\KeuanganBudget;
use App\Models\PushSubscription;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use App\Services\AffiliationBroadcastPushService;
use App\Services\BroadcastImageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;

test('V-ACT-01: broadcast image route canonicalizes paths, fails closed on orphans, enforces sanctum abilities, and stores privately', function () {
    Storage::fake('local');
    Storage::fake('public');

    $templateA = AffiliationTemplate::query()->create([
        'affiliation_type' => 'polytechnic',
        'affiliation_name' => 'Politeknik Alpha',
        'is_active' => true,
    ]);
    $templateB = AffiliationTemplate::query()->create([
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas Beta',
        'is_active' => true,
    ]);

    $admin = User::factory()->create([
        'is_admin' => User::ADMIN_LEVEL_ADMIN,
        'role' => 'admin',
        'account_status' => 'active',
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => $templateA->affiliation_type,
        'affiliation_name' => $templateA->affiliation_name,
        'affiliation_status' => 'verified',
    ]);
    $studentA = User::factory()->create([
        'account_status' => 'active',
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => $templateA->affiliation_type,
        'affiliation_name' => $templateA->affiliation_name,
        'affiliation_status' => 'verified',
    ]);
    $studentB = User::factory()->create([
        'account_status' => 'active',
        'affiliation_template_id' => $templateB->id,
        'affiliation_type' => $templateB->affiliation_type,
        'affiliation_name' => $templateB->affiliation_name,
        'affiliation_status' => 'verified',
    ]);
    $bannedStudentA = User::factory()->create([
        'account_status' => 'active',
        'banned_at' => now(),
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => $templateA->affiliation_type,
        'affiliation_name' => $templateA->affiliation_name,
        'affiliation_status' => 'verified',
    ]);

    $secretPath = 'broadcasts/2026/11/secret.webp';
    Storage::disk('local')->put($secretPath, 'private-webp-data');
    Storage::disk('public')->put($secretPath, 'legacy-public-webp-data');
    Storage::disk('public')->put('broadcasts/__normalized/secret.webp', 'internal-file');
    Storage::disk('public')->put('broadcasts/2026/11/orphan.webp', 'orphan-file');

    $broadcast = AffiliationBroadcast::query()->create([
        'created_by' => $admin->id,
        'title' => 'Scoped Broadcast',
        'body' => 'Confidential body',
        'image_path' => $secretPath,
        'target_mode' => AffiliationBroadcast::TARGET_MODE_AFFILIATION,
        'send_push' => false,
        'status' => AffiliationBroadcast::STATUS_DRAFT,
    ]);
    $broadcast->targets()->create([
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => $templateA->affiliation_type,
        'affiliation_name' => $templateA->affiliation_name,
    ]);

    // 1. Orphaned file with no DB record must fail closed (404).
    $this->get('/media/broadcasts/broadcasts/2026/11/orphan.webp')->assertNotFound();

    // 2. Path normalization/aliasing tricks must all return 404 for guests and unauthorized users.
    $maliciousPaths = [
        'broadcasts/./2026/11/secret.webp',
        'broadcasts//2026/11/secret.webp',
        'broadcasts/%2e/2026/11/secret.webp',
        'broadcasts/2026/11/./secret.webp',
        'broadcasts/2026/11/secret.webp/',
        'broadcasts/2026/11/secret.webp.',
        'broadcasts/2026/11/SECRET.WEBP',
        'broadcasts%5C2026%5C11%5Csecret.webp',
        'broadcasts/__NORMALIZED/secret.webp',
    ];

    expect(\App\Support\Security\BroadcastMediaPath::canonicalizeForRequest('broadcasts\\2026\\11\\secret.webp'))->toBeNull();

    foreach ($maliciousPaths as $maliciousPath) {
        $this->get('/media/broadcasts/'.$maliciousPath)->assertNotFound();
        $this->actingAs($studentB)->get('/media/broadcasts/'.$maliciousPath)->assertNotFound();
    }

    // 3. Demoted creator can no longer view unpublished draft images they previously created.
    $admin->forceFill([
        'is_admin' => User::ADMIN_LEVEL_USER,
        'role' => 'user',
    ])->save();
    $this->actingAs($admin->fresh())->get('/media/broadcasts/'.$secretPath)->assertNotFound();

    // 4. Publish for Template A: Sanctum Bearer token with mobile-api ability can view with private headers.
    $broadcast->update([
        'status' => AffiliationBroadcast::STATUS_PUBLISHED,
        'published_at' => now()->subMinute(),
    ]);

    $this->app['auth']->forgetGuards();
    session()->flush();

    $validToken = $studentA->createToken('mobile', [AuthController::MOBILE_API_ABILITY], now()->addDay())->plainTextToken;
    $limitedToken = $studentA->createToken('limited', ['other-ability'], now()->addDay())->plainTextToken;
    $bannedToken = $bannedStudentA->createToken('mobile', [AuthController::MOBILE_API_ABILITY], now()->addDay())->plainTextToken;

    $tokenResponse = $this->withToken($validToken)->get('/media/broadcasts/'.$secretPath);
    $tokenResponse->assertOk();
    expect((string) $tokenResponse->headers->get('cache-control'))->toContain('private');
    expect((string) $tokenResponse->headers->get('vary'))->toContain('Authorization');
    expect((string) $tokenResponse->headers->get('vary'))->toContain('Cookie');

    $this->app['auth']->forgetGuards();
    $this->withToken($limitedToken)->get('/media/broadcasts/'.$secretPath)->assertNotFound();
    $this->app['auth']->forgetGuards();
    $this->withToken($bannedToken)->get('/media/broadcasts/'.$secretPath)->assertNotFound();

    // 5. BroadcastImageService stores on private local disk (never public) and deletes safely from both disks.
    if (function_exists('imagecreatetruecolor') && function_exists('imagepng')) {
        $img = imagecreatetruecolor(32, 32);
        ob_start();
        imagepng($img);
        $pngBytes = (string) ob_get_clean();
        imagedestroy($img);

        $service = app(BroadcastImageService::class);
        $storedPath = $service->storeOptimized(UploadedFile::fake()->createWithContent('poster.png', $pngBytes));

        expect(Storage::disk('local')->exists($storedPath))->toBeTrue();
        expect(Storage::disk('public')->exists($storedPath))->toBeFalse();

        // Safe delete removes from both disks and ignores traversal strings.
        Storage::disk('public')->put($storedPath, 'legacy-copy');
        $service->delete('../outside.txt');
        $service->delete($storedPath);
        expect(Storage::disk('local')->exists($storedPath))->toBeFalse();
        expect(Storage::disk('public')->exists($storedPath))->toBeFalse();
    }
});

test('V-ACT-06: pending, rejected, empty-affiliation, and banned users cannot access affiliation-scoped broadcasts, media, avatars, or pushes', function () {
    Storage::fake('local');

    $templateA = AffiliationTemplate::query()->create([
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas A',
        'is_active' => true,
    ]);
    $templateB = AffiliationTemplate::query()->create([
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas B',
        'is_active' => true,
    ]);

    $admin = User::factory()->create([
        'is_admin' => User::ADMIN_LEVEL_ADMIN,
        'role' => 'admin',
        'account_status' => 'active',
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas A',
        'affiliation_status' => 'verified',
    ]);
    $admin->profileAvatar()->create([
        'image' => 'avatar-bytes',
        'mime_type' => 'image/webp',
        'width' => 64,
        'height' => 64,
        'size' => 12,
    ]);

    $imagePath = 'broadcasts/2026/11/aff-only.webp';
    Storage::disk('local')->put($imagePath, 'aff-image-bytes');

    $affBroadcast = AffiliationBroadcast::query()->create([
        'created_by' => $admin->id,
        'title' => 'Internal Afiliasi A',
        'body' => 'Hanya untuk verified A',
        'image_path' => $imagePath,
        'target_mode' => AffiliationBroadcast::TARGET_MODE_AFFILIATION,
        'send_push' => true,
        'status' => AffiliationBroadcast::STATUS_PUBLISHED,
        'published_at' => now()->subMinute(),
    ]);
    $affBroadcast->targets()->create([
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas A',
    ]);

    $globalBroadcast = AffiliationBroadcast::query()->create([
        'created_by' => $admin->id,
        'title' => 'Pengumuman Global',
        'body' => 'Untuk semua pengguna',
        'target_mode' => AffiliationBroadcast::TARGET_MODE_GLOBAL,
        'send_push' => false,
        'status' => AffiliationBroadcast::STATUS_PUBLISHED,
        'published_at' => now()->subMinute(),
    ]);

    $pendingUser = User::factory()->create([
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas A',
        'affiliation_status' => 'pending',
    ]);
    $rejectedUser = User::factory()->create([
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas A',
        'affiliation_status' => 'rejected',
    ]);
    $verifiedEmptyUser = User::factory()->create([
        'affiliation_template_id' => null,
        'affiliation_type' => null,
        'affiliation_name' => '',
        'affiliation_status' => 'verified',
    ]);
    $verifiedTemplateBCollidingName = User::factory()->create([
        'affiliation_template_id' => $templateB->id,
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas A',
        'affiliation_status' => 'verified',
    ]);
    $bannedVerifiedUser = User::factory()->create([
        'account_status' => 'active',
        'banned_at' => now(),
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas A',
        'affiliation_status' => 'verified',
    ]);
    $verifiedUserA = User::factory()->create([
        'account_status' => 'active',
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas A',
        'affiliation_status' => 'verified',
    ]);

    foreach ([$pendingUser, $rejectedUser, $verifiedEmptyUser, $verifiedTemplateBCollidingName] as $blockedUser) {
        $this->actingAs($blockedUser)
            ->get(route('pengumuman.index'))
            ->assertOk()
            ->assertSee('Pengumuman Global')
            ->assertDontSee('Internal Afiliasi A');

        $this->app['auth']->forgetGuards();
        session()->flush();
        $token = $blockedUser->createToken('mobile', [AuthController::MOBILE_API_ABILITY], now()->addDay())->plainTextToken;
        $apiIds = collect($this->withToken($token)->getJson(route('api.v1.pengumuman.index'))->assertOk()->json('data'))
            ->pluck('id')
            ->all();
        expect($apiIds)->toBe([$globalBroadcast->id]);

        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->actingAs($blockedUser, 'web')->get(route('pengumuman.show', $affBroadcast))->assertNotFound();
        $this->actingAs($blockedUser, 'web')->get('/media/broadcasts/'.$imagePath)->assertNotFound();
    }

    // Creator avatar restricted strictly to users who can see the creator's broadcast:
    // Because globalBroadcast is visible to pending/rejected, test isolated creator with ONLY affiliation broadcast.
    $isolatedAdmin = User::factory()->create([
        'is_admin' => User::ADMIN_LEVEL_ADMIN,
        'role' => 'admin',
        'account_status' => 'active',
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas A',
        'affiliation_status' => 'verified',
    ]);
    $isolatedAdmin->profileAvatar()->create([
        'image' => 'isolated-avatar',
        'mime_type' => 'image/webp',
        'width' => 64,
        'height' => 64,
        'size' => 15,
    ]);
    $isolatedBroadcast = AffiliationBroadcast::query()->create([
        'created_by' => $isolatedAdmin->id,
        'title' => 'Isolated Afiliasi A',
        'body' => 'Body',
        'target_mode' => AffiliationBroadcast::TARGET_MODE_AFFILIATION,
        'status' => AffiliationBroadcast::STATUS_PUBLISHED,
        'published_at' => now()->subMinute(),
    ]);
    $isolatedBroadcast->targets()->create([
        'affiliation_template_id' => $templateA->id,
        'affiliation_type' => 'university',
        'affiliation_name' => 'Universitas A',
    ]);

    $this->actingAs($pendingUser)->get(route('pengumuman.creator-avatar', $isolatedAdmin))->assertNotFound();
    $this->actingAs($rejectedUser)->get(route('pengumuman.creator-avatar', $isolatedAdmin))->assertNotFound();
    $this->actingAs($verifiedUserA)->get(route('pengumuman.creator-avatar', $isolatedAdmin))->assertOk();

    // Banned verified user must see 0 broadcasts via scopeVisibleToUser.
    expect(AffiliationBroadcast::query()->visibleToUser($bannedVerifiedUser)->count())->toBe(0);

    // Push recipientQuery must include only active, unbanned, verified Template A users.
    foreach ([$pendingUser, $rejectedUser, $verifiedEmptyUser, $verifiedTemplateBCollidingName, $bannedVerifiedUser, $verifiedUserA] as $i => $u) {
        PushSubscription::query()->create([
            'user_id' => $u->id,
            'endpoint' => 'https://push.example.test/sub/'.$i,
            'p256dh' => 'key',
            'auth_token' => 'auth',
        ]);
    }

    $pushService = new class extends AffiliationBroadcastPushService
    {
        public function exposedRecipientIds(AffiliationBroadcast $broadcast): array
        {
            return $this->recipientQuery($broadcast)->pluck('id')->all();
        }
    };

    expect($pushService->exposedRecipientIds($affBroadcast))->toBe([$verifiedUserA->id]);
});

test('V-ACT-05 & V-LAT-22: password reset, web/api password update, and admin password update revoke stale sessions and tokens while AuthenticateSession blocks stale web sessions', function () {
    Notification::fake();

    // Part A: Password Reset revokes DB sessions, Sanctum tokens, rotates remember_token, and invalidates active non-DB web session via AuthenticateSession.
    $user = User::factory()->create([
        'password' => Hash::make('old-password-123'),
        'remember_token' => 'initial-remember-token',
    ]);

    DB::table('sessions')->insert([
        'id' => 'stale-db-session',
        'user_id' => $user->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'StaleBrowser',
        'payload' => 'payload',
        'last_activity' => now()->timestamp,
    ]);
    $user->tokens()->create([
        'name' => 'mobile-app',
        'token' => hash('sha256', 'token-before-reset'),
        'abilities' => [AuthController::MOBILE_API_ABILITY],
    ]);

    // Log in on an active web session first via Volt login component.
    Volt::test('pages.auth.login')
        ->set('form.email', $user->email)
        ->set('form.password', 'old-password-123')
        ->call('login')
        ->assertHasNoErrors();
    $this->get('/workspace/dashboard')->assertOk();

    // Trigger password reset via forgot-password -> reset-password.
    Volt::test('pages.auth.forgot-password')
        ->set('email', $user->email)
        ->call('sendPasswordResetLink');

    $resetToken = null;
    Notification::assertSentTo($user, ResetPasswordNotification::class, function ($notification) use (&$resetToken) {
        $resetToken = $notification->token;

        return true;
    });

    Volt::test('pages.auth.reset-password', ['token' => $resetToken])
        ->set('email', $user->email)
        ->set('password', 'new-password-456')
        ->set('password_confirmation', 'new-password-456')
        ->call('resetPassword')
        ->assertHasNoErrors();

    $user->refresh();
    expect($user->remember_token)->not->toBe('initial-remember-token');
    $this->assertDatabaseMissing('sessions', ['id' => 'stale-db-session']);
    expect($user->tokens()->count())->toBe(0);

    // Previously authenticated web session (simulated as a fresh HTTP request via forgetGuards) must now be rejected by AuthenticateSession.
    $this->app['auth']->forgetGuards();
    $this->get('/workspace/dashboard')->assertRedirect('/login');

    // Part B: Web password update keeps current session alive under AuthenticateSession, rotates remember_token, revokes other DB sessions & tokens.
    $this->app['auth']->forgetGuards();
    $this->app['auth']->shouldUse('web');
    Volt::test('pages.auth.login')
        ->set('form.email', $user->email)
        ->set('form.password', 'new-password-456')
        ->call('login')
        ->assertHasNoErrors();
    $this->get('/workspace/dashboard')->assertOk();

    // Capture the active web session ID after login + dashboard request.
    $currentSessionId = request()->hasSession() ? request()->session()->getId() : session()->getId();
    DB::table('sessions')->insert([
        [
            'id' => $currentSessionId,
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'CurrentBrowser',
            'payload' => 'payload',
            'last_activity' => now()->timestamp,
        ],
        [
            'id' => 'other-web-session',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.2',
            'user_agent' => 'OtherBrowser',
            'payload' => 'payload',
            'last_activity' => now()->timestamp,
        ],
    ]);
    $user->tokens()->create([
        'name' => 'mobile-app-2',
        'token' => hash('sha256', 'token-before-web-update'),
        'abilities' => [AuthController::MOBILE_API_ABILITY],
    ]);

    $rememberBeforeWebUpdate = $user->remember_token;

    Volt::test('profile.update-password-form')
        ->set('current_password', 'new-password-456')
        ->set('password', 'web-updated-789')
        ->set('password_confirmation', 'web-updated-789')
        ->call('updatePassword')
        ->assertHasNoErrors();

    $user->refresh();
    expect($user->remember_token)->not->toBe($rememberBeforeWebUpdate);
    $this->assertDatabaseHas('sessions', ['id' => $currentSessionId, 'user_id' => $user->id]);
    $this->assertDatabaseMissing('sessions', ['id' => 'other-web-session']);
    expect($user->tokens()->count())->toBe(0);

    // Current web session MUST remain authenticated!
    $this->get('/workspace/dashboard')->assertOk();

    // Part C: Mobile API password update revokes ALL DB sessions, ALL tokens, and invalidates active web session via AuthenticateSession.
    $savedWebSession = session()->all();
    $this->app['auth']->forgetGuards();
    session()->flush();
    $apiToken = $user->createToken('mobile-api', [AuthController::MOBILE_API_ABILITY], now()->addDay())->plainTextToken;
    $this->withToken($apiToken)->patchJson(route('api.v1.profile.password.update'), [
        'current_password' => 'web-updated-789',
        'password' => 'api-updated-999',
        'password_confirmation' => 'api-updated-999',
    ])->assertOk();

    $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
    expect($user->fresh()->tokens()->count())->toBe(0);

    // Restore the web browser's pre-change session state and confirm AuthenticateSession rejects it.
    $this->app['auth']->forgetGuards();
    $this->app['auth']->shouldUse('web');
    session()->replace($savedWebSession);
    $this->get('/workspace/dashboard')->assertRedirect('/login');

    // Part D: SuperAdmin password update via UpdateManagedUserAction revokes target sessions & tokens and rotates remember_token.
    $superAdmin = User::factory()->create([
        'is_admin' => User::ADMIN_LEVEL_SUPER_ADMIN,
        'role' => 'super_admin',
        'account_status' => 'active',
    ]);
    DB::table('sessions')->insert([
        'id' => 'target-admin-reset-session',
        'user_id' => $user->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'TargetBrowser',
        'payload' => 'payload',
        'last_activity' => now()->timestamp,
    ]);
    $user->tokens()->create([
        'name' => 'target-token',
        'token' => hash('sha256', 'target-token-secret'),
        'abilities' => [AuthController::MOBILE_API_ABILITY],
    ]);
    $rememberBeforeAdmin = $user->fresh()->remember_token;

    $this->actingAs($superAdmin)
        ->put(route('endmin.users.update', $user), [
            'name' => $user->name,
            'email' => $user->email,
            'email_verified' => '1',
            'account_status' => 'active',
            'affiliation_status' => 'pending',
            'password' => 'admin-reset-1234',
            'password_confirmation' => 'admin-reset-1234',
        ])
        ->assertSessionHasNoErrors();

    $user->refresh();
    expect($user->remember_token)->not->toBe($rememberBeforeAdmin);
    $this->assertDatabaseMissing('sessions', ['id' => 'target-admin-reset-session']);
    expect($user->tokens()->count())->toBe(0);
});

test('V-LAT-17: keuangan anggaran view eliminates inline JS interpolation and renders safe data attributes for adversarial category names', function () {
    $user = User::factory()->create([
        'email_verified_at' => now(),
    ]);

    $categories = [
        "Makan Jum'at",
        "');alert(1);//",
        '"</script><script>alert(1)</script>',
    ];

    foreach ($categories as $idx => $kategori) {
        if ($idx < 2) {
            KeuanganBudget::create([
                'user_id' => $user->id,
                'kategori' => $kategori,
                'nominal_limit' => 500000,
                'bulan' => (int) now()->month,
                'tahun' => (int) now()->year,
            ]);
        } else {
            Keuangan::create([
                'user_id' => $user->id,
                'jenis' => 'pengeluaran',
                'kategori' => $kategori,
                'nominal' => 100000,
                'tanggal' => now()->toDateString(),
            ]);
        }
    }

    $response = $this->actingAs($user)->get(route('keuangan.anggaran'));
    $response->assertOk();

    $html = $response->getContent();
    expect($html)->not->toContain('onclick="populateBudgetForm(');
    expect($html)->not->toContain('onsubmit="return confirm(');
    expect($html)->toContain('data-budget-populate');
    expect($html)->toContain('data-budget-delete-form');
    expect($html)->toContain('data-budget-kategori="Makan Jum&#039;at"');
    expect($html)->toContain('data-budget-kategori="&#039;);alert(1);//"');
    expect($html)->toContain('data-budget-kategori="&quot;&lt;/script&gt;&lt;script&gt;alert(1)&lt;/script&gt;"');
});
