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

$settings = [
    'deployment' => env('MONITOR_APP_DEPLOYMENT'),
    'environment' => env('MONITOR_APP_ENVIRONMENT'),
    'company' => env('MONITOR_APP_COMPANY'),
    'scope' => env('MONITOR_APP_SCOPE'),
    'recovery' => env('MONITOR_APP_RECOVERY_USER_ID'),
    'usage' => env('MONITOR_APP_USAGE_USER_ID'),
    'nodes' => $nodes,
];

// Operator-created config is separate from .env. Never combine origins or restore a revoked grant.
$managed = dirname(__DIR__).'/.monitor-app-api.json';
if (is_file($managed) && ! is_link($managed) && is_readable($managed) && (fileperms($managed) & 0027) === 0) {
    $manual = array_filter(array_diff_key($settings, ['nodes' => true]), static fn ($v) => $v !== null);
    foreach ($nodes as $node) {
        foreach ([$node['epoch'], ...$node['usage'], ...$node['recovery']] as $value) {
            if ($value !== null) {
                $manual[] = $value;
            }
        }
    }
    if (! $manual) {
        $saved = json_decode(file_get_contents($managed), true);
        if (is_array($saved) && ! array_diff_key($settings, $saved)) {
            return $saved;
        }
    }
}

return $settings;
