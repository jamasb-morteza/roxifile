<?php

return [
    // Explicit deployment opt-in. Never fall back to unsandboxed execution.
    'enabled' => (bool) env('ROXI_DOCUMENT_RENDERER_ENABLED', false),
];
