<?php

use App\Domains\Files\Http\Controllers\TextToSpeechController;
use App\Domains\Telegram\Http\Controllers\TelegramProxyController;
use App\Http\Middleware\EnsureTtsApiKey;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::post('v1/ai/text-to-speech', TextToSpeechController::class)
    ->middleware([EnsureTtsApiKey::class, 'throttle:20,1'])
    ->name('api.v1.ai.text-to-speech');

// Session-authenticated administrative JSON API, sharing the panel's rate limit.
// No anonymous probing, arbitrary target addresses, or credential inputs.
Route::post('v1/admin/telegram/proxy-probe', [TelegramProxyController::class, 'probe'])
    ->middleware(['web', 'auth', 'can:start-telegram-worker', RequirePassword::class, 'throttle:6,1,telegram-proxy-probe:'])
    ->name('api.v1.admin.telegram.proxy-probe');

Route::get('v1/admin/telegram/proxy-probe/history', [TelegramProxyController::class, 'probeHistory'])
    ->middleware(['web', 'auth', 'can:start-telegram-worker', RequirePassword::class, 'throttle:30,1,telegram-proxy-history:'])
    ->name('api.v1.admin.telegram.proxy-probe.history');
