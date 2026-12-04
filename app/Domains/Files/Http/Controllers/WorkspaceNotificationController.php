<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Services\WorkspaceNotifications;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class WorkspaceNotificationController
{
    public function index(Request $request, WorkspaceNotifications $notices): Response
    {
        return response()->json($notices->snapshot($request->user()), 200, ['Cache-Control' => 'private, no-store']);
    }

    public function read(Request $request, string $notification, WorkspaceNotifications $notices): Response
    {
        $query = $notices->query($request->user())->whereKey($notification);
        abort_unless((clone $query)->exists(), 404);
        $query->whereNull('read_at')->update(['read_at' => now()]);

        return response()->noContent();
    }

    public function readAll(Request $request, WorkspaceNotifications $notices): Response
    {
        $notices->query($request->user())->whereNull('read_at')->update(['read_at' => now()]);

        return response()->noContent();
    }

    public function preferences(Request $request): Response
    {
        $data = $request->validate(['email_enabled' => ['required', 'boolean']]);
        $request->user()->forceFill(['workspace_email_notifications' => $data['email_enabled']])->save();

        return response()->noContent();
    }
}
