<?php

return [
    // Candidate ingress, temporary-part forwarding and fenced publication; frontend not enabled.
    'enabled' => (bool) env('ROXI_TUS_ENABLED', false),
    'publication_enabled' => (bool) env('ROXI_TUS_PUBLICATION_ENABLED', false),
    'auto_reconnect_enabled' => (bool) env('ROXI_TUS_AUTO_RECONNECT_ENABLED', false),
    'auto_dirty_recovery_enabled' => (bool) env('ROXI_TUS_AUTO_DIRTY_RECOVERY_ENABLED', false),
    'forward_enabled' => (bool) env('ROXI_TUS_FORWARD_ENABLED', false),
    'part_timeout_seconds' => (int) env('ROXI_TUS_PART_TIMEOUT_SECONDS', 90),
    'max_part_attempts' => (int) env('ROXI_TUS_MAX_PART_ATTEMPTS', 5),
    'generation_max_age_seconds' => (int) env('ROXI_TUS_GENERATION_MAX_AGE_SECONDS', 3600),
    'max_generation_restarts' => (int) env('ROXI_TUS_MAX_GENERATION_RESTARTS', 2),
    'backlog_bytes' => (int) env('ROXI_TUS_BACKLOG_BYTES', 0),
    'allow_encrypted' => (bool) env('ROXI_TUS_ALLOW_ENCRYPTED', false),
    'allow_plaintext' => (bool) env('ROXI_TUS_ALLOW_PLAINTEXT', false),
    'max_global_bytes' => (int) env('ROXI_TUS_MAX_GLOBAL_BYTES', 4 * 1024 ** 3),
    'min_free_bytes' => (int) env('ROXI_TUS_MIN_FREE_BYTES', 64 * 1024 ** 2),
    'ttl_hours' => (int) env('ROXI_TUS_TTL_HOURS', 24),
];
