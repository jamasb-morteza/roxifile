<?php

return [
    // Candidate ingress, temporary-part forwarding and fenced publication; frontend not enabled.
    'enabled' => (bool) env('ROXI_TUS_ENABLED', false),
    'publication_enabled' => (bool) env('ROXI_TUS_PUBLICATION_ENABLED', false),
    'auto_reconnect_enabled' => (bool) env('ROXI_TUS_AUTO_RECONNECT_ENABLED', false),
    'auto_dirty_recovery_enabled' => (bool) env('ROXI_TUS_AUTO_DIRTY_RECOVERY_ENABLED', false),
    // Experimental: only already-owned, drained personal IPC sessions.
    'personal_proxy_handoff_enabled' => (bool) env('ROXI_TUS_PERSONAL_PROXY_HANDOFF_ENABLED', false),
    // Worker recycle is separately opt-in and requires dirty-session recovery.
    'auto_stuck_recovery_enabled' => (bool) env('ROXI_TUS_AUTO_STUCK_RECOVERY_ENABLED', false),
    'ipc_drain_max_seconds' => (int) env('ROXI_TUS_IPC_DRAIN_MAX_SECONDS', 60),
    'forward_enabled' => (bool) env('ROXI_TUS_FORWARD_ENABLED', false),
    'parallel_parts' => (int) env('ROXI_TUS_PARALLEL_PARTS', 1),
    // Experimental personal-session admission; never expands a parent lease.
    'music_aware_adaptive_enabled' => (bool) env('ROXI_TUS_MUSIC_AWARE_ADAPTIVE_ENABLED', false),
    // V2 requires the parent adaptive flag; V1 remains the default policy.
    'music_latency_adaptive_enabled' => (bool) env('ROXI_TUS_MUSIC_LATENCY_ADAPTIVE_ENABLED', false),
    // V3 requires both earlier flags; tolerate isolated slow successful windows.
    'music_resilient_adaptive_enabled' => (bool) env('ROXI_TUS_MUSIC_RESILIENT_ADAPTIVE_ENABLED', false),
    // Weighted TUS coordinator leases across all workers. Reserve headroom
    // for other traffic; this is not a vendor socket or music admission cap.
    'max_global_parts' => (int) env('ROXI_TUS_MAX_GLOBAL_PARTS', 16),
    'max_account_parts' => (int) env('ROXI_TUS_MAX_ACCOUNT_PARTS', 10),
    'reserved_global_parts' => (int) env('ROXI_TUS_RESERVED_GLOBAL_PARTS', 2),
    'reserved_account_parts' => (int) env('ROXI_TUS_RESERVED_ACCOUNT_PARTS', 2),
    'profile_parts' => (bool) env('ROXI_TUS_PROFILE_PARTS', false),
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
