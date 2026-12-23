<?php

namespace App\Console\Commands\Monitoring;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class AppApiRetention extends Command
{
    protected $signature = 'monitor:api-retention';

    protected $description = 'アプリAPI監視の期限処理と滞留確認（監視owner専用）';

    public function handle(): int
    {
        $owner = config('monitoring.deployment.check_owner_node');
        if (! $owner || $owner !== config('monitoring.deployment.node_code')) {
            $this->error('監視ownerで実行してください。');

            return self::FAILURE;
        }
        $lock = fopen(storage_path('framework/api-retention.lock'), 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            return self::FAILURE;
        }
        try {
            return $this->expire();
        } finally {
            fclose($lock);
        }
    }

    private function expire(): int
    {
        $now = now()->getTimestamp();
        $end = hrtime(true) + 5000000000;
        $budget = 2000;
        $db = DB::connection('monitor_store');
        $lag = false;
        // Expire obsolete snapshots without removing a source updated during cleanup.
        $old = $db->table('monitor_api_nodes')->where('received', '<', $now - 365 * 86400);
        $expired = (clone $old)->limit(25)->pluck('source');
        if ($expired->isNotEmpty()) {
            $budget -= $old->whereIn('source', $expired)->delete();
        }
        $targets = [
            ['events', null, 365 * 86400],
            ['windows', 300, 14 * 86400], ['windows', 3600, 90 * 86400], ['windows', 86400, 400 * 86400],
            ['nonces', null, 601],
        ];
        // First give every queue a fair share, then reuse spare capacity on backlogs.
        $pending = [];
        foreach ($targets as [$table,$seconds,$ttl]) {
            $q = $db->table('monitor_api_'.$table)->where('at', '<', $now - $ttl - ($seconds ?? 0));
            if ($seconds) {
                $q->where('seconds', $seconds);
            }
            $pending[] = $q;
        }
        $queues = $pending;
        $batch = 400;
        while ($pending && $budget > 0 && hrtime(true) < $end) {
            foreach ($pending as $index => $query) {
                if (! $budget || hrtime(true) >= $end) {
                    break;
                }
                $limit = min($batch, $budget);
                $ids = (clone $query)->orderBy('at')->orderBy('id')->limit($limit)->pluck('id');
                $deleted = $ids->isEmpty() ? 0 : (clone $query)->whereIn('id', $ids)->delete();
                $budget -= $deleted;
                if ($deleted < $limit) {
                    unset($pending[$index]);
                }
            }
            $batch = 500;
        }
        foreach ($targets as $i => [$table,$seconds,$ttl]) {
            if ((clone $queues[$i])->where('at', '<', $now - $ttl - 86400 - ($seconds ?? 0))->exists()) {
                $this->warn("API retention backlog {$table} {$seconds}");
                $lag = true;
            }
        }
        $this->info('API expired rows: '.(2000 - $budget));

        return $lag ? self::FAILURE : self::SUCCESS;
    }
}
