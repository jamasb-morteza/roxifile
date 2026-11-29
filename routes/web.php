<?php

use App\Domains\Identity\Http\Controllers\GoogleAuthenticationController;
use App\Domains\Identity\Http\Controllers\UpdateLocaleController;
use App\Domains\Media\Http\Controllers\ListeningDashboardController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Inertia;

Route::inertia('/', 'Welcome')->name('home');
Route::post('locale', UpdateLocaleController::class)->name('locale.update');

Route::middleware('guest')->prefix('auth/google')->name('auth.google.')->group(function () {
    Route::get('redirect', [GoogleAuthenticationController::class, 'redirect'])->name('redirect');
    Route::get('callback', [GoogleAuthenticationController::class, 'callback'])->name('callback');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', ListeningDashboardController::class)->name('dashboard');
});

Route::get('documentation', function () {
    $guides = [];
    foreach (['en', 'fa'] as $locale) {
        $guides[$locale] = Str::markdown(file_get_contents(base_path("docs/USER_GUIDE.{$locale}.md")), [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
    }

    return Inertia::render('Documentation', ['guides' => $guides]);
})->middleware('auth')->name('documentation');

require __DIR__.'/settings.php';
require __DIR__.'/files.php';
