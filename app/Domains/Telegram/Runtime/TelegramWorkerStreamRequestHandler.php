<?php

namespace App\Domains\Telegram\Runtime;

use Amp\Http\HttpStatus;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;

class TelegramWorkerStreamRequestHandler implements RequestHandler
{
    public function __construct(
        private readonly TelegramUploadStreamRequestHandler $uploads,
        private readonly TelegramDownloadStreamRequestHandler $downloads,
        private readonly MusicDiscoveryRequestHandler $musicDiscovery,
    ) {}

    public function handleRequest(Request $request): Response
    {
        // A recovery exit stops admission on both the Redis queue and the
        // HTTP bridge. Existing responses may drain through the server.
        if (RoxiEventHandler::$stopRequested) {
            return new Response(HttpStatus::SERVICE_UNAVAILABLE, ['Retry-After' => '5', 'Cache-Control' => 'no-store']);
        }

        if ($request->getMethod() === 'GET' && preg_match('~^/music/accounts/([1-9][0-9]*)/dialogs$~D', $request->getUri()->getPath(), $matches) === 1) {
            return $this->musicDiscovery->handleRequest($request, (int) $matches[1]);
        }

        if ($request->getMethod() === 'GET' && preg_match('~^/music/accounts/([1-9][0-9]*)/chats/(-?[1-9][0-9]*)/search/([0-9]+)/([0-9]+)$~D', $request->getUri()->getPath(), $matches) === 1) {
            return $this->musicDiscovery->handleRequest($request, (int) $matches[1], "search:{$matches[2]}:{$matches[3]}:{$matches[4]}");
        }
        if (in_array($request->getMethod(), ['GET', 'HEAD'], true) && preg_match('~^/music/accounts/([1-9][0-9]*)/chats/(-?[1-9][0-9]*)/tracks/([1-9][0-9]*)$~D', $request->getUri()->getPath(), $matches) === 1) {
            return $this->musicDiscovery->handleRequest($request, (int) $matches[1], "stream:{$matches[2]}:{$matches[3]}");
        }

        return match ($request->getMethod()) {
            'PUT' => $this->uploads->handleRequest($request),
            'GET', 'HEAD' => $this->downloads->handleRequest($request),
            default => new Response(HttpStatus::NOT_FOUND),
        };
    }
}
