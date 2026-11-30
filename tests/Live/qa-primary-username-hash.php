<?php

// This is the only value read from the main deployment. Do not export .env.
require __DIR__.'/../../vendor/autoload.php';

try {
    $values = Dotenv\Dotenv::parse(file_get_contents(__DIR__.'/../../.env'));
    $username = strtolower(ltrim(trim((string) ($values['TELEGRAM_ROXI_USERNAME'] ?? '')), '@'));
    if (! preg_match('/^[a-z0-9_]{3,32}$/D', $username)) {
        throw new RuntimeException('Primary username is missing.');
    }
    echo hash('sha256', $username);
} catch (Throwable) {
    fwrite(STDERR, "Cannot verify the configured primary Telegram username. Refusing live QA.\n");
    exit(1);
}
