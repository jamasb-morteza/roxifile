<?php

namespace App\Domains\Identity\Http\Controllers\Settings;

use App\Domains\Identity\Actions\ManageSharingContacts;
use App\Domains\Identity\Actions\ManageSharingDevices;
use App\Domains\Identity\Http\Requests\Settings\SharingContactCardRequest;
use App\Domains\Identity\Http\Requests\Settings\SharingContactStatusRequest;
use App\Domains\Identity\Services\OfflineScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class SharingContactController
{
    public function index(Request $request, ManageSharingDevices $devices, OfflineScope $scope): Response
    {
        $user = $request->user();

        return Inertia::render('settings/TrustedRecipients', [
            'scope' => $devices->scope($user),
            'instance' => $scope->forUser($user)['instance'],
            'userId' => $user->id,
        ])->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    public function inventory(Request $request, ManageSharingDevices $devices, ManageSharingContacts $contacts): JsonResponse
    {
        $devices->assertScope($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'));

        return response()->json(['devices' => $contacts->inventory($request->user())])->header('Cache-Control', 'private, no-store');
    }

    public function change(SharingContactCardRequest $request, ManageSharingDevices $devices, ManageSharingContacts $contacts): JsonResponse
    {
        $scope = $devices->assertScope($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'));
        $contacts->change($request->user(), $scope, $request->toDto());

        return response()->json(['updated' => true])->header('Cache-Control', 'private, no-store');
    }

    public function status(SharingContactStatusRequest $request, ManageSharingDevices $devices, ManageSharingContacts $contacts): JsonResponse
    {
        $devices->assertScope($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'));

        return response()->json(['active' => $contacts->active($request->toDto())])->header('Cache-Control', 'private, no-store');
    }
}
