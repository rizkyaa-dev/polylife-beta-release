<?php

use App\Http\Controllers\Ai\AiChatController;
use App\Http\Controllers\Ai\AiChatSessionController;
use App\Http\Controllers\Ai\AiRunStatusController;
use App\Http\Controllers\Ai\AiScienceExecutionController;
use App\Http\Controllers\Api\AiAssistantSettingsController;
use App\Http\Controllers\Api\AiConversationController;
use App\Http\Controllers\Api\AiEntitlementController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\MidtransWebhookController;
use App\Http\Controllers\Api\CatatanController;
use App\Http\Controllers\Api\JadwalController;
use App\Http\Controllers\Api\KeuanganController;
use App\Http\Controllers\Api\MobilePushDeviceController;
use App\Http\Controllers\Api\PengumumanController;
use App\Http\Controllers\Api\ProfileAvatarController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ReminderController;
use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\Api\TodolistController;
use Illuminate\Support\Facades\Route;

$userWriteMiddleware = ['throttle:api-write', 'prevent-duplicate-write'];

Route::post('webhooks/midtrans', [MidtransWebhookController::class, 'handle'])
    ->middleware('throttle:120,1')
    ->name('api.webhooks.midtrans');

Route::prefix('v1')->group(function () use ($userWriteMiddleware) {
    Route::post('auth/register', [AuthController::class, 'register'])
        ->middleware('throttle:5,1')
        ->name('api.v1.auth.register');

    Route::post('auth/forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware('throttle:5,1')
        ->name('api.v1.auth.forgot-password');

    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:10,1')
        ->name('api.v1.auth.login');

    Route::middleware(['auth:sanctum', 'api-active', 'abilities:'.AuthController::MOBILE_API_ABILITY])->group(function () use ($userWriteMiddleware) {
        Route::get('auth/me', [AuthController::class, 'me'])->name('api.v1.auth.me');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('api.v1.auth.logout');
        Route::post('auth/logout-all', [AuthController::class, 'logoutAll'])->name('api.v1.auth.logout-all');
        Route::put('push/device', MobilePushDeviceController::class)
            ->middleware('throttle:30,1')->name('api.v1.push.device');
        Route::patch('profile', [ProfileController::class, 'update'])->middleware($userWriteMiddleware)->name('api.v1.profile.update');
        Route::patch('profile/password', [ProfileController::class, 'updatePassword'])->middleware($userWriteMiddleware)->name('api.v1.profile.password.update');
        Route::delete('profile/account', [ProfileController::class, 'deleteAccount'])->middleware($userWriteMiddleware)->name('api.v1.profile.account.destroy');
        Route::post('profile/affiliation-request', [ProfileController::class, 'submitAffiliationRequest'])->middleware($userWriteMiddleware)->name('api.v1.profile.affiliation-request.store');
        Route::delete('profile/affiliation-request', [ProfileController::class, 'cancelAffiliationRequest'])->middleware($userWriteMiddleware)->name('api.v1.profile.affiliation-request.destroy');
        Route::post('profile/avatar', [ProfileController::class, 'uploadAvatar'])->middleware($userWriteMiddleware)->name('api.v1.profile.avatar.store');
        Route::delete('profile/avatar', [ProfileController::class, 'deleteAvatar'])->middleware($userWriteMiddleware)->name('api.v1.profile.avatar.destroy');
        Route::get('profile/avatar', ProfileAvatarController::class)->name('api.v1.profile.avatar');

        Route::get('sync/pull', [SyncController::class, 'pull'])->name('api.v1.sync.pull');
        Route::post('sync/push', [SyncController::class, 'push'])
            ->middleware('throttle:api-write')
            ->name('api.v1.sync.push');

        Route::prefix('ai')->name('api.v1.ai.')->group(function () use ($userWriteMiddleware) {
            Route::post('science/{execution}/claim', [AiScienceExecutionController::class, 'claim'])
                ->whereNumber('execution')->middleware('throttle:60,1')->name('science.claim');
            Route::post('science/{execution}/submit', [AiScienceExecutionController::class, 'submit'])
                ->whereNumber('execution')->middleware('throttle:60,1')->name('science.submit');

            Route::middleware(['throttle:90,1,ai-mobile-read', 'cache.headers:private;no_store'])->group(function () {
                Route::get('assistant-settings', [AiAssistantSettingsController::class, 'show'])->name('assistant-settings.show');
                Route::get('entitlement', [AiEntitlementController::class, 'show'])->name('entitlement');
                Route::get('welcome', [AiConversationController::class, 'welcome'])->name('welcome');
                Route::get('sessions', [AiConversationController::class, 'index'])->name('sessions.index');
                Route::get('sessions/{session}', [AiConversationController::class, 'show'])->whereNumber('session')->name('sessions.show');
                Route::get('runs/{run}', [AiRunStatusController::class, 'mobileRunStatus'])->whereNumber('run')->name('runs.show');
                Route::get('runs/{run}/events', [AiRunStatusController::class, 'mobileEvents'])->whereNumber('run')->name('runs.events');
            });

            Route::patch('assistant-settings', [AiAssistantSettingsController::class, 'update'])
                ->middleware([...$userWriteMiddleware, 'cache.headers:private;no_store'])
                ->name('assistant-settings.update');

            Route::patch('settings/thinking', [AiAssistantSettingsController::class, 'updateThinking'])
                ->middleware(['throttle:ai-thinking-sync', 'cache.headers:private;no_store'])
                ->name('settings.thinking.update');

            Route::delete('sessions/{session}', [AiChatSessionController::class, 'destroy'])
                ->whereNumber('session')
                ->middleware($userWriteMiddleware)
                ->name('sessions.destroy');

            Route::post('chat', [AiChatController::class, 'sendMobileMessage'])
                ->middleware(['throttle:api-write', 'throttle:ai-chat'])
                ->name('chat');

            Route::post('action/confirm', [AiChatController::class, 'confirmAction'])
                ->middleware($userWriteMiddleware)
                ->name('action.confirm');

            Route::post('action/reject', [AiChatController::class, 'rejectAction'])
                ->middleware($userWriteMiddleware)
                ->name('action.reject');
        });

        Route::get('catatan', [CatatanController::class, 'index'])->name('api.v1.catatan.index');
        Route::post('catatan', [CatatanController::class, 'store'])->middleware($userWriteMiddleware)->name('api.v1.catatan.store');
        Route::get('catatan/trash', [CatatanController::class, 'trash'])->name('api.v1.catatan.trash');
        Route::get('catatan/{catatan}', [CatatanController::class, 'show'])
            ->whereNumber('catatan')
            ->name('api.v1.catatan.show');
        Route::match(['put', 'patch'], 'catatan/{catatan}', [CatatanController::class, 'update'])
            ->middleware($userWriteMiddleware)
            ->whereNumber('catatan')
            ->name('api.v1.catatan.update');
        Route::delete('catatan/{catatan}', [CatatanController::class, 'destroy'])
            ->middleware($userWriteMiddleware)
            ->whereNumber('catatan')
            ->name('api.v1.catatan.destroy');
        Route::patch('catatan/{catatan}/restore', [CatatanController::class, 'restore'])
            ->middleware($userWriteMiddleware)
            ->whereNumber('catatan')
            ->name('api.v1.catatan.restore');
        Route::delete('catatan/{catatan}/force-delete', [CatatanController::class, 'forceDelete'])
            ->middleware($userWriteMiddleware)
            ->whereNumber('catatan')
            ->name('api.v1.catatan.force-delete');

        Route::get('pengumuman', [PengumumanController::class, 'index'])->name('api.v1.pengumuman.index');
        Route::get('pengumuman/{broadcast}', [PengumumanController::class, 'show'])
            ->whereNumber('broadcast')
            ->name('api.v1.pengumuman.show');
        Route::get('reminder', [ReminderController::class, 'index'])->name('api.v1.reminder.index');
        Route::get('reminder/options', [ReminderController::class, 'options'])->name('api.v1.reminder.options');
        Route::get('reminder/next', [ReminderController::class, 'next'])->name('api.v1.reminder.next');
        Route::post('reminder', [ReminderController::class, 'store'])->middleware($userWriteMiddleware)->name('api.v1.reminder.store');
        Route::delete('reminder/{reminder}', [ReminderController::class, 'destroy'])
            ->middleware($userWriteMiddleware)
            ->whereNumber('reminder')
            ->name('api.v1.reminder.destroy');

        Route::get('todolist', [TodolistController::class, 'index'])->name('api.v1.todolist.index');
        Route::post('todolist', [TodolistController::class, 'store'])->middleware($userWriteMiddleware)->name('api.v1.todolist.store');
        Route::match(['put', 'patch'], 'todolist/{todolist}', [TodolistController::class, 'update'])
            ->middleware($userWriteMiddleware)
            ->whereNumber('todolist')
            ->name('api.v1.todolist.update');
        Route::delete('todolist/{todolist}', [TodolistController::class, 'destroy'])
            ->middleware($userWriteMiddleware)
            ->whereNumber('todolist')
            ->name('api.v1.todolist.destroy');

        Route::get('keuangan/statistik', [\App\Http\Controllers\Api\KeuanganStatistikController::class, 'index'])
            ->name('api.v1.keuangan.statistik');
        Route::get('keuangan/anggaran', [\App\Http\Controllers\Api\KeuanganBudgetController::class, 'index'])
            ->name('api.v1.keuangan.anggaran.index');
        Route::post('keuangan/anggaran', [\App\Http\Controllers\Api\KeuanganBudgetController::class, 'store'])
            ->middleware($userWriteMiddleware)
            ->name('api.v1.keuangan.anggaran.store');
        Route::delete('keuangan/anggaran/{budget}', [\App\Http\Controllers\Api\KeuanganBudgetController::class, 'destroy'])
            ->middleware($userWriteMiddleware)
            ->whereNumber('budget')
            ->name('api.v1.keuangan.anggaran.destroy');

        Route::get('keuangan', [KeuanganController::class, 'index'])->name('api.v1.keuangan.index');
        Route::post('keuangan', [KeuanganController::class, 'store'])->middleware($userWriteMiddleware)->name('api.v1.keuangan.store');
        Route::get('keuangan/{keuangan}', [KeuanganController::class, 'show'])
            ->whereNumber('keuangan')
            ->name('api.v1.keuangan.show');
        Route::match(['put', 'patch'], 'keuangan/{keuangan}', [KeuanganController::class, 'update'])
            ->middleware($userWriteMiddleware)
            ->whereNumber('keuangan')
            ->name('api.v1.keuangan.update');
        Route::delete('keuangan/{keuangan}', [KeuanganController::class, 'destroy'])
            ->middleware($userWriteMiddleware)
            ->whereNumber('keuangan')
            ->name('api.v1.keuangan.destroy');

        Route::get('jadwal', [JadwalController::class, 'index'])->name('api.v1.jadwal.index');
        Route::post('jadwal', [JadwalController::class, 'store'])->middleware($userWriteMiddleware)->name('api.v1.jadwal.store');
        Route::get('jadwal/{jadwal}', [JadwalController::class, 'show'])
            ->whereNumber('jadwal')
            ->name('api.v1.jadwal.show');
        Route::match(['put', 'patch'], 'jadwal/{jadwal}', [JadwalController::class, 'update'])
            ->middleware($userWriteMiddleware)
            ->whereNumber('jadwal')
            ->name('api.v1.jadwal.update');
        Route::delete('jadwal/{jadwal}', [JadwalController::class, 'destroy'])
            ->middleware($userWriteMiddleware)
            ->whereNumber('jadwal')
            ->name('api.v1.jadwal.destroy');
    });
});
