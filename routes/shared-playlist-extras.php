<?php

use App\Domains\Media\Http\Controllers\SharedPlaylistPlaybackController;
use Illuminate\Support\Facades\Route;

Route::post('shared-playlists/{token}/entries/{entry}/playback', SharedPlaylistPlaybackController::class)
    ->where(['token' => '[a-f0-9]{64}', 'entry' => '[0-9]+'])->middleware(['auth', 'throttle:120,1,shared-playback'])->name('shared-playlist-extras.playback');
