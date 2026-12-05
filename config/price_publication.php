<?php

return [
    'tenant' => (int) env('MONITOR_PRICE_CLIENT_ID', 0),
    // Node code -> base64 Ed25519 public key, fixed at deployment.
    'nodes' => json_decode((string) env('MONITOR_PRICE_WEB_KEYS', '{}'), true),
];
