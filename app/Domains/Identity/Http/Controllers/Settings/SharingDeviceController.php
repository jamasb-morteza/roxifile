<?php

namespace App\Domains\Identity\Http\Controllers\Settings;

use App\Domains\Identity\Actions\ManageSharingDevices;
use App\Domains\Identity\Http\Requests\Settings\SharingDeviceEnrollmentRequest;
use App\Domains\Identity\Http\Requests\Settings\SharingDeviceProofRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class SharingDeviceController
{
    public function index(Request $request, ManageSharingDevices $devices): Response
    {
        return Inertia::render('settings/SharingDevices', [
            'scope' => $devices->scope($request->user()),
            'available' => $devices->available(),
        ])->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    public function listing(Request $request, ManageSharingDevices $devices): JsonResponse
    {
        $devices->assertScope($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'));

        return response()->json(['devices' => $devices->listing($request->user())])->header('Cache-Control', 'private, no-store');
    }

    public function begin(SharingDeviceEnrollmentRequest $request, ManageSharingDevices $devices): JsonResponse
    {
        $scope = $devices->assertScope($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'));

        return response()->json($devices->begin($request->user(), $scope, $request->session()->getId(), $request->toDto()))->header('Cache-Control', 'private, no-store');
    }

    public function finish(SharingDeviceProofRequest $request, ManageSharingDevices $devices): JsonResponse
    {
        $scope = $devices->assertScope($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'));
        $devices->finish($request->user(), $scope, $request->session()->getId(), $request->toDto());

        return response()->json(['registered' => true], 201)->header('Cache-Control', 'private, no-store');
    }

    public function destroy(Request $request, string $fingerprint, ManageSharingDevices $devices): JsonResponse
    {
        $scope = $devices->assertScope($request->user(), (string) $request->header('X-Roxifile-Sharing-Scope'));
        $devices->revoke($request->user(), $scope, $fingerprint);

        return response()->json(['revoked' => true])->header('Cache-Control', 'private, no-store');
    }
}
