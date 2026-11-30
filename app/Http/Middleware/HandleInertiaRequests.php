<?php

namespace App\Http\Middleware;

use App\Domains\Identity\Services\OfflineScope;
use App\Domains\Telegram\Actions\ListStorageConnectionOptions;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'locale' => app()->getLocale(),
            'direction' => app()->isLocale('fa') ? 'rtl' : 'ltr',
            'availableLocales' => [
                ['code' => 'en', 'name' => 'English'],
                ['code' => 'fa', 'name' => 'فارسی'],
            ],
            'offlineScope' => $user === null ? null : app(OfflineScope::class)->forUser($user),
            'auth' => [
                'user' => $user,
            ],
            'storageChats' => fn (): array => $user !== null ? app(ListStorageConnectionOptions::class)->handle($user)['filters'] : [],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
