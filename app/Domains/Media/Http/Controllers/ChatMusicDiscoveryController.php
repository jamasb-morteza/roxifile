<?php

namespace App\Domains\Media\Http\Controllers;

use App\Domains\Telegram\Actions\AuthorizeMusicDiscovery;
use App\Domains\Telegram\Actions\DiscoverMusicChats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ChatMusicDiscoveryController
{
    public function index(Request $request, AuthorizeMusicDiscovery $access): JsonResponse
    {
        return response()->json(['connections' => $access->options($request->user())])->header('Cache-Control', 'private, no-store');
    }

    public function chats(Request $request, int $account, DiscoverMusicChats $discovery): JsonResponse
    {
        return response()->json(['chats' => $discovery->handle($request->user(), $account)])->header('Cache-Control', 'private, no-store');
    }
}
