<?php

// Use the existing roster during the transition. Monitoring only needs the node names.
$nodes = env('MONITOR_PRICE_WEB_NODES');
$previous = json_decode((string) env('MONITOR_PRICE_WEB_KEYS', '{}'), true);

return [
    'tenant' => (int) env('MONITOR_PRICE_CLIENT_ID', 0),
    'nodes' => $nodes === null ? array_keys(is_array($previous) ? $previous : [])
        : array_values(array_unique(array_filter(array_map('trim', explode(',', $nodes))))),
];
