<?php

$mode = env('ROXI_CSP_MODE', env('APP_ENV', 'production') === 'production' ? 'report-only' : 'off');
if (! in_array($mode, ['off', 'report-only', 'enforce'], true)) {
    throw new InvalidArgumentException('ROXI_CSP_MODE must be off, report-only or enforce.');
}

// Exact origins only. No wildcards, credentials, paths or additional directives.
$origins = array_values(array_filter(array_map(trim(...), explode(',', (string) env('ROXI_CSP_CONNECT_ORIGINS', '')))));
foreach ($origins as $origin) {
    if (! preg_match('~\A(?:https?|wss?)://(?:[a-zA-Z0-9.-]+|\[[a-fA-F0-9:]+\])(?::[0-9]{1,5})?\z~D', $origin)) {
        throw new InvalidArgumentException('ROXI_CSP_CONNECT_ORIGINS must contain exact HTTP or WebSocket origins.');
    }
    $parts = parse_url($origin);
    if ($parts === false || (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535))) {
        throw new InvalidArgumentException('Invalid CSP connection origin.');
    }
}

return ['csp_mode' => $mode, 'connect_origins' => $origins];
