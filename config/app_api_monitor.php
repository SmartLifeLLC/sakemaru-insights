<?php

// Separate credentials per node and stream. Rotation preserves the node's sequence.
$nodes = [];
foreach (['api-1', 'api-2'] as $index => $alias) {
    $prefix = 'MONITOR_APP_'.($index + 1).'_';
    $nodes[$alias] = [
        'epoch' => env($prefix.'EPOCH'),
        'usage' => [env($prefix.'USAGE'), env($prefix.'USAGE_OLD')],
        'recovery' => [env($prefix.'RECOVERY'), env($prefix.'RECOVERY_OLD')],
    ];
}

return [
    'deployment' => env('MONITOR_APP_DEPLOYMENT'),
    'environment' => env('MONITOR_APP_ENVIRONMENT'),
    'company' => env('MONITOR_APP_COMPANY'),
    'scope' => env('MONITOR_APP_SCOPE'),
    'recovery' => env('MONITOR_APP_RECOVERY_USER_ID'),
    'usage' => env('MONITOR_APP_USAGE_USER_ID'),
    'nodes' => $nodes,
];
