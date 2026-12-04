<?php

use App\Domains\Files\Http\Controllers\SaveSharedFileController;
use App\Http\Middleware\ProtectSharingResponse;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', ProtectSharingResponse::class])->group(function (): void {
    Route::get('shared-copy-options', [SaveSharedFileController::class, 'options'])->middleware('throttle:60,1,shared-copy-options')->name('shared-copies.options');
    Route::post('s/{token}/files/{file}/save', [SaveSharedFileController::class, 'link'])->where(['token' => '[a-f0-9]{64}', 'file' => '[0-9]+'])->middleware('throttle:20,1,shared-copy')->name('shared-copies.link');
    Route::post('workspaces/{workspace}/files/{file}/save', [SaveSharedFileController::class, 'workspace'])->whereNumber(['workspace', 'file'])->middleware('throttle:20,1,shared-copy')->name('shared-copies.workspace');
});

require __DIR__.'/shared-playlist-extras.php';
