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
if ($argc > 2 || ($argc === 2 && ! preg_match('/^--socks5-port=([0-9]{1,5})$/D', $argv[1], $matches))) {
    fwrite(STDERR, "Usage: php tests/Live/setup-qa-mtproto.php [--socks5-port=2080]\n");
    exit(2);
}
if ($argc === 2) {
    $proxyOverride = (int) $matches[1];
    if ($proxyOverride < 1 || $proxyOverride > 65535) {
        fwrite(STDERR, "Invalid SOCKS5 port.\n");
        exit(2);
    }
}

umask(0077);
$home = posix_getpwuid(posix_geteuid())['dir'];
$root = $home.'/.local/share/roxifile-sharing-qa';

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
    unset($values, $username);

    fwrite(STDOUT, "Dedicated MTProto QA setup. Use a disposable Telegram user with its own username, not the existing Roxi account.\n");
    fwrite(STDOUT, "Create two NEW private broadcast channels in that account, with only the QA user as member:\n");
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
        $session->initialize($appId, $appHash, $protectedHash);
        unset($appHash);
    }
    chdir($root);
    $session->connect(true, $protectedHash, $proxyOverride);
    fwrite(STDOUT, "MTProto connected. Checking the authorized QA account and private channels...\n");
    $session->discover();
    $session->destinations();
    fwrite(STDOUT, "QA Session authorized; both private empty channels verified.\n");
    fwrite(STDOUT, "Run tests/Live/run-encrypted-sharing-isolated.sh --live from the project.\n");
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
