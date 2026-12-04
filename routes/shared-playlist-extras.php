<?php

use App\Domains\Files\Http\Controllers\SaveSharedFileController;
use App\Domains\Media\Http\Controllers\GuestSharedPlaylistController;
use App\Domains\Media\Http\Controllers\SharedPlaylistController;
use App\Domains\Media\Http\Controllers\SharedPlaylistCoverController;
use App\Domains\Media\Http\Controllers\SharedPlaylistPlaybackController;
use App\Http\Middleware\ProtectSharingResponse;
use Illuminate\Support\Facades\Route;

Route::post('shared-playlists/{token}/entries/{entry}/playback', SharedPlaylistPlaybackController::class)
    ->where(['token' => '[a-f0-9]{64}', 'entry' => '[0-9]+'])->middleware(['auth', ProtectSharingResponse::class, 'throttle:120,1,shared-playback'])->name('shared-playlist-extras.playback');

Route::prefix('p/{token}')->where(['token' => '[a-f0-9]{64}'])->name('shared-playlist-extras.guest.')->middleware(ProtectSharingResponse::class)->group(function (): void {
    Route::get('/', [GuestSharedPlaylistController::class, 'show'])->middleware('throttle:30,1,guest-playlist')->name('show');
    Route::post('entries/{entry}/prepare', [GuestSharedPlaylistController::class, 'prepare'])->whereNumber('entry')->middleware('throttle:10,1,guest-playlist-prepare')->name('prepare');
    Route::get('entries/{entry}/status', [GuestSharedPlaylistController::class, 'status'])->whereNumber('entry')->middleware('throttle:60,1,guest-playlist-status')->name('status');
    Route::get('entries/{entry}/stream', [GuestSharedPlaylistController::class, 'stream'])->whereNumber('entry')->middleware('throttle:60,1,guest-playlist-stream')->name('stream');
});
Route::prefix('shared-playlists/{token}/cover')->where(['token' => '[a-f0-9]{64}'])->name('shared-playlist-extras.cover.')->middleware(ProtectSharingResponse::class)->group(function (): void {
    Route::get('/', [SharedPlaylistCoverController::class, 'show'])->middleware('throttle:120,1,shared-cover')->name('show');
    Route::post('/', [SharedPlaylistCoverController::class, 'store'])->middleware(['auth', 'throttle:10,1,shared-cover-edit'])->name('store');
    Route::delete('/', [SharedPlaylistCoverController::class, 'destroy'])->middleware(['auth', 'throttle:10,1,shared-cover-edit'])->name('destroy');
});

Route::post('shared-playlists/{token}/entries/{entry}/save', [SaveSharedFileController::class, 'playlist'])->where(['token' => '[a-f0-9]{64}', 'entry' => '[0-9]+'])->middleware(['auth', ProtectSharingResponse::class, 'throttle:20,1,shared-copy'])->name('shared-playlist-extras.save');
Route::put('shared-playlists/{token}/entries/{entry}/copy-permission', [SharedPlaylistController::class, 'copyPermission'])->where(['token' => '[a-f0-9]{64}', 'entry' => '[0-9]+'])->middleware(['auth', ProtectSharingResponse::class, 'throttle:30,1,shared-copy-consent'])->name('shared-playlist-extras.copy-permission');
