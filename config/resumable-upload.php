<?php

return [
    // Candidate ingress only: no worker, publication or frontend integration.
    'enabled' => (bool) env('ROXI_TUS_ENABLED', false),
    'allow_encrypted' => (bool) env('ROXI_TUS_ALLOW_ENCRYPTED', false),
    'allow_plaintext' => (bool) env('ROXI_TUS_ALLOW_PLAINTEXT', false),
    'max_global_bytes' => (int) env('ROXI_TUS_MAX_GLOBAL_BYTES', 4 * 1024 ** 3),
    'min_free_bytes' => (int) env('ROXI_TUS_MIN_FREE_BYTES', 64 * 1024 ** 2),
    'ttl_hours' => (int) env('ROXI_TUS_TTL_HOURS', 24),
];
