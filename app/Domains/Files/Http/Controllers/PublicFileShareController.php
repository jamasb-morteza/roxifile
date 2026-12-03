<?php

namespace App\Domains\Files\Http\Controllers;

use App\Domains\Files\Actions\AccessFileShare;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PublicFileShareController
{
    public function show(Request $request, string $token, AccessFileShare $access): Response
    {
        $request->validate(['directory_id' => ['nullable', 'integer', 'min:1']]);
        $share = $access->resolve($token);
        $authorized = $access->authorized($share, $request);
        $recipientDenied = $share->recipient_id !== null && ((int) $request->user()?->id !== (int) $share->recipient_id || $request->user()?->email_verified_at === null);
        if ($recipientDenied && $request->user() === null) {
            $request->session()->put('url.intended', route('public-shares.show', $token));
        }
        $data = $authorized ? $access->listing($share, $request->integer('directory_id') ?: null) : [];
        $canSave = $authorized && $share->permission === 'downloader' && $request->user()?->email_verified_at !== null && $request->user()->deletion_requested_at === null;
        if ($authorized && $share->permission === 'downloader' && $request->user() === null) {
            $request->session()->put('url.intended', route('public-shares.show', ['token' => $token, 'directory_id' => $request->integer('directory_id') ?: null]));
        }

        $nonce = bin2hex(random_bytes(16));

        return response()->view('public-share', [
            ...$data, 'token' => $token, 'authorized' => $authorized, 'recipientDenied' => $recipientDenied,
            'shareName' => $authorized ? $share->name : null, 'permission' => $share->permission,
            'remaining' => $share->download_limit === null ? null : max(0, $share->download_limit - $share->download_count),
            'access' => $access, 'nonce' => $nonce, 'csrf' => $request->session()->token(), 'canSave' => $canSave, 'guest' => $request->user() === null,
        ], 200, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow', 'X-Frame-Options' => 'DENY', 'Content-Security-Policy' => "default-src 'none'; script-src 'nonce-{$nonce}'; style-src 'nonce-{$nonce}'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'"]);
    }

    public function unlock(Request $request, string $token, AccessFileShare $access): Response
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:72']]);
        $access->unlock($token, $request, $data['password']);

        return response()->json(['unlocked' => true]);
    }

    public function quota(Request $request, string $token, AccessFileShare $access): Response
    {
        return response()->json($access->quota($token, $request), 200, [
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function prepare(Request $request, string $token, int $file, AccessFileShare $access): Response
    {
        $access->prepare($token, $request, $file, $request->boolean('preview'));

        return response()->json(['accepted' => true], 202, ['Cache-Control' => 'private, no-store']);
    }

    public function status(Request $request, string $token, int $file, AccessFileShare $access): Response
    {
        return response()->json($access->status($token, $request, $file), 200, ['Cache-Control' => 'private, no-store']);
    }

    public function download(Request $request, string $token, int $file, AccessFileShare $access): Response
    {
        return $access->download($token, $request, $file, $request->boolean('preview'));
    }
}
