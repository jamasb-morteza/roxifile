<?php

use App\Domains\Identity\Http\Controllers\Settings\MailSettingsController;
use App\Domains\Identity\Http\Controllers\Settings\ProfileController;
use App\Domains\Identity\Http\Controllers\Settings\SecurityController;
use App\Domains\Identity\Http\Controllers\Settings\SharingContactController;
use App\Domains\Identity\Http\Controllers\Settings\SharingDeviceController;
use App\Domains\Identity\Http\Controllers\Settings\UserManagementController;
use App\Domains\Telegram\Http\Controllers\AdminTelegramConnectionController;
use App\Domains\Telegram\Http\Controllers\PollPersonalTelegramLoginController;
use App\Domains\Telegram\Http\Controllers\RoxiLoginController;
use App\Domains\Telegram\Http\Controllers\TelegramProxyController;
use App\Domains\Telegram\Http\Controllers\TelegramSettingsController;
use App\Domains\Telegram\Http\Controllers\TransferMetricsHistoryController;
use App\Domains\Telegram\Http\Controllers\UpdateRoxiSharingController;
use App\Domains\Telegram\Http\Controllers\UpdateTelegramWorkerSettingsController;
use App\Domains\Telegram\Http\Controllers\WorkerResourceModeController;
use App\Http\Middleware\ProtectSharingResponse;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::get('settings', fn () => redirect()->route('profile.edit'));

    Route::prefix('settings/users')->name('settings.users.')->middleware(['can:manage-users', RequirePassword::class])->group(function () {
        Route::get('/', [UserManagementController::class, 'index'])->name('index');
        Route::post('/', [UserManagementController::class, 'store'])->name('store');
        Route::put('personal-account-quota', [UserManagementController::class, 'updatePersonalQuota'])->name('personal-quota');
        Route::patch('{user}', [UserManagementController::class, 'update'])->name('update');
        Route::post('{user}/verify-email', [UserManagementController::class, 'verifyEmail'])->name('verify-email');
        Route::delete('{user}', [UserManagementController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('settings/mail')->name('settings.mail.')->middleware(['can:manage-users', RequirePassword::class])->group(function () {
        Route::get('/', [MailSettingsController::class, 'index'])->name('index');
        Route::put('/', [MailSettingsController::class, 'update'])->name('update');
        Route::delete('/', [MailSettingsController::class, 'destroy'])->name('destroy');
        Route::post('test', [MailSettingsController::class, 'test'])->middleware('throttle:3,1')->name('test');
    });

    Route::prefix('settings/connections')->name('settings.connections.')->middleware(['can:administer-telegram-connections', RequirePassword::class])->group(function () {
        Route::get('/', [AdminTelegramConnectionController::class, 'index'])->name('index');
        Route::get('transfer-metrics', TransferMetricsHistoryController::class)->middleware('throttle:30,1')->name('transfer-metrics');
        Route::get('resource-mode', [WorkerResourceModeController::class, 'show'])->name('resource-mode.show');
        Route::put('resource-mode', [WorkerResourceModeController::class, 'update'])->middleware('throttle:10,1')->name('resource-mode.update');
        Route::put('roxi-sharing', UpdateRoxiSharingController::class)->name('roxi-sharing');
        Route::patch('{connection}', [AdminTelegramConnectionController::class, 'update'])->name('update');
        Route::post('{connection}/verify', [AdminTelegramConnectionController::class, 'verify'])->name('verify');
        Route::delete('{connection}', [AdminTelegramConnectionController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('settings/proxies')->name('settings.proxies.')->middleware(['can:start-telegram-worker', RequirePassword::class])->group(function () {
        Route::get('/', [TelegramProxyController::class, 'index'])->name('index');
        Route::post('/', [TelegramProxyController::class, 'store'])->name('store');
        Route::put('default', [TelegramProxyController::class, 'setDefault'])->name('default');
        Route::post('probe', [TelegramProxyController::class, 'probe'])->middleware('throttle:6,1,telegram-proxy-probe:')->name('probe');
        Route::get('probe/history', [TelegramProxyController::class, 'probeHistory'])->middleware('throttle:30,1,telegram-proxy-history:')->name('probe.history');
        Route::patch('{proxy}', [TelegramProxyController::class, 'update'])->name('update');
        Route::delete('{proxy}', [TelegramProxyController::class, 'destroy'])->name('destroy');
    });

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');

    Route::get('settings/telegram', TelegramSettingsController::class)->name('telegram.settings');
    Route::post('settings/telegram/accounts/{connection}/login-status', PollPersonalTelegramLoginController::class)
        ->middleware('throttle:30,1,telegram-personal-status:')->name('telegram.personal.login-status');
    Route::put('settings/telegram/proxy', UpdateTelegramWorkerSettingsController::class)
        ->middleware(['can:start-telegram-worker', RequirePassword::class])
        ->name('telegram.proxy.update');

    Route::get('settings/telegram/roxi-login/confirm', [RoxiLoginController::class, 'confirmAccess'])
        ->middleware(['can:start-telegram-worker', RequirePassword::class])
        ->name('telegram.roxi.confirm');

    Route::prefix('settings/telegram/roxi-login')->middleware([
        'can:start-telegram-worker',
        RequirePassword::class,
        'throttle:6,1',
    ])->name('telegram.roxi.login.')->group(function () {
        Route::post('phone', [RoxiLoginController::class, 'start'])->name('phone');
        Route::post('code', [RoxiLoginController::class, 'completeCode'])->name('code');
        Route::post('password', [RoxiLoginController::class, 'completePassword'])->name('password');
        Route::post('cancel', [RoxiLoginController::class, 'cancel'])->name('cancel');
    });
});

Route::middleware(['auth'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::prefix('settings/sharing-devices')->name('settings.sharing-devices.')->middleware([ProtectSharingResponse::class, 'verified', RequirePassword::using('password.confirm', 300)])->group(function () {
        Route::get('/', [SharingDeviceController::class, 'index'])->name('index');
        Route::get('devices', [SharingDeviceController::class, 'listing'])->middleware('throttle:60,1')->name('listing');
        Route::post('challenge', [SharingDeviceController::class, 'begin'])->middleware('throttle:10,1')->name('begin');
        Route::post('confirm', [SharingDeviceController::class, 'finish'])->middleware('throttle:10,1')->name('finish');
        Route::delete('{fingerprint}', [SharingDeviceController::class, 'destroy'])->where('fingerprint', '[a-f0-9]{64}')->middleware('throttle:10,1')->name('destroy');
    });

    Route::prefix('settings/trusted-recipients')->name('settings.trusted-recipients.')->middleware([ProtectSharingResponse::class, 'verified', RequirePassword::using('password.confirm', 300)])->group(function () {
        Route::get('/', [SharingContactController::class, 'index'])->name('index');
        Route::get('inventory', [SharingContactController::class, 'inventory'])->middleware('throttle:60,1,sharing-contact-inventory')->name('inventory');
        Route::put('card', [SharingContactController::class, 'change'])->middleware('throttle:10,1,sharing-contact-change')->name('change');
        Route::post('status', [SharingContactController::class, 'status'])->middleware('throttle:120,1,sharing-contact-status')->name('status');
    });

    Route::inertia('settings/encrypted-sharing-demo', 'settings/EncryptedSharingDemo')->name('settings.encrypted-sharing-demo.index');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/Appearance')->name('appearance.edit');
    Route::inertia('settings/offline-storage', 'settings/OfflineStorage')->name('settings.offline-storage.edit');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
