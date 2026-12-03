<?php

declare(strict_types=1);

use danog\MadelineProto\RPCErrorException;
use Tests\Live\QaMtprotoSession;

require __DIR__.'/../../vendor/autoload.php';

if (PHP_SAPI !== 'cli' || ! posix_isatty(STDIN) || posix_geteuid() === 0) {
    fwrite(STDERR, "Run this setup yourself in a private, unprivileged terminal.\n");
    exit(1);
}

$proxyOverride = null;
$profile = 'default';
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--profile=dc2' && $profile === 'default') {
        $profile = 'dc2';
    } elseif ($proxyOverride === null && preg_match('/^--socks5-port=([0-9]{1,5})$/D', $argument, $matches)) {
        $proxyOverride = (int) $matches[1];
        if ($proxyOverride < 1 || $proxyOverride > 65535) {
            fwrite(STDERR, "Invalid SOCKS5 port.\n");
            exit(2);
        }
    } else {
        fwrite(STDERR, "Usage: php tests/Live/setup-qa-mtproto.php [--profile=dc2] [--socks5-port=2080]\n");
        exit(2);
    }
}

umask(0077);
$home = posix_getpwuid(posix_geteuid())['dir'];
$root = QaMtprotoSession::profileRoot($home, $profile);

function prompt(string $label): string
{
    fwrite(STDOUT, $label);
    $line = fgets(STDIN);
    if ($line === false) {
        throw new RuntimeException('Setup cancelled.');
    }

    return trim($line);
}

try {
    $values = Dotenv\Dotenv::parse(file_get_contents(__DIR__.'/../../.env'));
    $username = strtolower(ltrim(trim((string) ($values['TELEGRAM_ROXI_USERNAME'] ?? '')), '@'));
    if (! preg_match('/^[a-z0-9_]{3,32}$/D', $username)) {
        throw new RuntimeException('The main Roxi username must be configured.');
    }
    $protectedHash = hash('sha256', $username);
    $appCredentials = $profile === 'dc2' ? [
        'id' => $values['TELEGRAM_APP_ID'] ?? null,
        'hash' => $values['TELEGRAM_API_HASH'] ?? null,
    ] : [];
    unset($values, $username);

    fwrite(STDOUT, "Dedicated MTProto QA setup. Use a disposable Telegram user with its own username, not the existing Roxi account.\n");
    fwrite(STDOUT, "Create two NEW private broadcast channels in that account, with only the QA user as member:\n");
    if ($profile === 'dc2') {
        fwrite(STDOUT, "DC2 profile: use a different disposable account from the existing QA account. Telegram decides the home DC.\n");
    }
    foreach (QaMtprotoSession::TITLES as $title) {
        fwrite(STDOUT, "  $title\n");
    }
    if (prompt('Confirm the account/channels are disposable and the local session storage and backups are encrypted (type QA): ') !== 'QA') {
        throw new RuntimeException('Setup not authorized.');
    }
    if (! is_dir($root) && ! mkdir($root, 0700, true)) {
        throw new RuntimeException('Cannot create private QA directory.');
    }
    $session = new QaMtprotoSession($root);
    if (file_exists($root.'/pending.json')) {
        throw new RuntimeException('Previous QA send/cleanup is unresolved. Review the journal first.');
    }
    if (! $session->hasConfig()) {
        if ($profile === 'dc2') {
            // Explicitly selected DC2 QA profile reuses application credentials,
            // not the application's authenticated Telegram session or storage.
            $appId = filter_var($appCredentials['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $appHash = $appCredentials['hash'] ?? '';
            if ($appId === false || ! is_string($appHash) || ! preg_match('/^[a-f0-9]{32}$/D', $appHash)) {
                throw new RuntimeException('QA application credentials in .env are missing or invalid.');
            }
            fwrite(STDOUT, "Using Telegram application credentials from .env (values hidden).\n");
        } else {
            $appId = filter_var(prompt('QA Telegram API ID: '), FILTER_VALIDATE_INT);
            // Keep the API hash out of shell history, command arguments and stdout.
            passthru('stty -echo', $status);
            if ($status !== 0) {
                throw new RuntimeException('Cannot disable terminal echo.');
            }
            try {
                $appHash = prompt('QA Telegram API hash: ');
            } finally {
                passthru('stty echo');
                fwrite(STDOUT, "\n");
            }
            if ($appId === false) {
                throw new RuntimeException('Invalid API ID.');
            }
        }
        $session->initialize($appId, $appHash, $protectedHash);
        unset($appHash);
    }
    unset($appCredentials);
    chdir($root);
    $session->connect(true, $protectedHash, $proxyOverride);
    fwrite(STDOUT, "MTProto connected. Checking the authorized QA account and private channels...\n");
    $session->discover();
    $session->destinations();
    fwrite(STDOUT, "QA Session authorized; both private empty channels verified. Home DC and payload route must be verified by the runner.\n");
    fwrite(STDOUT, $profile === 'dc2'
        ? "Run tests/Live/run-tus-music-qos-matrix.sh --dc=2 --preflight-only from the project.\n"
        : "Run tests/Live/run-encrypted-sharing-isolated.sh --live from the project.\n");
} catch (Throwable $error) {
    // Never print MadelineProto exceptions (they can contain session details).
    if ($error instanceof RPCErrorException && $error->rpc === 'AUTH_TOKEN_EXPIRED') {
        fwrite(STDERR, "QA QR token expired. Retry setup and use the manual phone-number option instead of scanning the QR.\n");
        exit(1);
    }
    $safe = $error instanceof RuntimeException && str_starts_with($error->getMessage(), 'QA ');
    fwrite(STDERR, ($safe ? $error->getMessage() : 'QA setup stopped ('.get_class($error).'). Verify the dedicated account, API credentials, exact channel names, privacy and network.')."\n");
    exit(1);
}
