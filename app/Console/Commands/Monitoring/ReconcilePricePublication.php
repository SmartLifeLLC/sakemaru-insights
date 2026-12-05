<?php

namespace App\Console\Commands\Monitoring;

use App\Monitoring\Services\PricePublication;
use Dotenv\Dotenv;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class ReconcilePricePublication extends Command
{
    protected $signature = 'monitor:reconcile-prices';
    protected $description = 'Apply the company standard price request on this enrolled Web node';
    private string $dir;

    public function handle(PricePublication $control): int
    {
        try {
            $this->dir = rtrim((string) getenv('MONITOR_PRICE_AGENT_DIR'), '/');
            if (!str_starts_with($this->dir, '/') || !is_dir($this->dir)) {
                throw new RuntimeException('Missing local identity.');
            }
            $lock = fopen($this->dir.'/monitor-reconcile.lock', 'c');
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                $this->info('Local worker is already running.');
                return self::SUCCESS;
            }
            $node = (string) config('monitoring.deployment.node_code');
            $secret = base64_decode(trim((string) file_get_contents($this->dir.'/identity')), true);
            if (!$secret || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES
                || base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret)) !== ($control->nodes()[$node] ?? null)) {
                throw new RuntimeException('Local node identity is not enrolled.');
            }
            $request = $control->current();
            if (!$control->eligible($request)) {
                $this->worker('hold', $control->tenant());
                return self::SUCCESS;
            }
            $stateFile = $this->dir.'/sequence.json';
            $state = file_exists($stateFile) ? json_decode(file_get_contents($stateFile), true, flags: JSON_THROW_ON_ERROR)
                : ['seq' => 0, 'floors' => []];
            if (!is_int($state['seq'] ?? null) || !is_array($state['floors'] ?? null)) {
                throw new RuntimeException('Local receipt sequence is invalid.');
            }
            $prior = $control->receipts($request, $state['floors']);
            $date = $control->conflictingDate($prior);
            $repair = $state['repair'] ?? [];
            $repairId = $date ? $request->generation.'/'.$date : null;
            if (($repair['id'] ?? null) !== $repairId) {
                $repair = ['id' => $repairId, 'attempts' => 0, 'last' => 0];
            }
            $force = $date && $repair['attempts'] < 3 && time() - $repair['last'] >= 600;
            if ($force) {
                ++$repair['attempts'];
                $repair['last'] = time();
            }
            if ($repairId || $control->agreement($prior)) {
                $state['repair'] = $repair;
            }
            $this->save($stateFile, $state);
            $record = function (string $status, ?array $meta, ?int $until = null) use ($control, $request, $node, $secret, &$state, $stateFile, $date) {
                ++$state['seq'];
                $this->save($stateFile, $state);
                $control->record($request, ['deployment' => $control->deployment(), 'tenant' => $control->tenant(),
                    'generation' => $request->generation, 'node' => $node, 'seq' => $state['seq'], 'at' => time(),
                    'status' => $status, 'meta' => $meta, 'until' => $until,
                    'repair_limit' => $date && ($state['repair']['attempts'] ?? 0) >= 3], $secret);
            };
            try {
                $meta = $this->worker($force ? 'repair' : 'prepare', $control->tenant());
            } catch (Throwable $e) {
                $reason = in_array($e->getMessage(), ['configuration', 'credentials', 'audit', 'publication'], true)
                    ? $e->getMessage() : 'worker';
                try {
                    $this->worker('hold', $control->tenant());
                } finally {
                    $record($reason, null);
                }
                throw new RuntimeException($reason);
            }
            $record('ready', $meta);
            $receipts = $control->receipts($request, $state['floors']);
            $this->save($stateFile, $state);
            $grant = $control->agreement($receipts);
            $latest = $control->current();
            if (!$grant || !$control->eligible($latest) || $latest->generation !== $request->generation) {
                $this->worker('hold', $control->tenant());
                $this->info('Awaiting matching receipts from all Web nodes.');
                return self::SUCCESS;
            }
            $this->worker('grant', $control->tenant(), $grant + ['generation' => $request->generation]);
            $control->establish($request->generation);
            $record('serving', $meta, $grant['until']);
            $this->info('Standard price index is available.');
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e::class === RuntimeException::class ? $e->getMessage() : 'Price worker failed. Check node configuration.');
            return self::FAILURE;
        } finally {
            if (isset($lock) && is_resource($lock)) {
                fclose($lock);
            }
        }
    }

    private function save(string $path, array $state): void
    {
        $tmp = tempnam($this->dir, '.seq-');
        try {
            $bytes = json_encode($state, JSON_THROW_ON_ERROR);
            if (!$tmp || file_put_contents($tmp, $bytes) !== strlen($bytes) || !rename($tmp, $path)) {
                throw new RuntimeException('Could not persist node sequence.');
            }
        } finally {
            if ($tmp && file_exists($tmp)) {
                unlink($tmp);
            }
        }
    }

    private function worker(string $op, int $tenant, ?array $input = null): array
    {
        // These paths belong to the local service account, never to a DB row or browser input.
        $artisan = (string) getenv('MONITOR_PRICE_SEARCH_ARTISAN');
        if (!str_starts_with($artisan, '/') || basename($artisan) !== 'artisan' || !is_file($artisan)) {
            throw new RuntimeException('Missing trusted Search installation.');
        }
        $env = array_fill_keys(array_keys(getenv() + $_ENV + $_SERVER), false);
        $env['PATH'] = '/usr/local/bin:/usr/bin:/bin';
        $file = $this->dir.'/search.env';
        if (is_file($file)) {
            $env = array_replace($env, Dotenv::parse(file_get_contents($file)));
        }
        $process = new Process([PHP_BINARY, $artisan, 'prices:manage-node', $op, (string) $tenant, '--no-ansi'],
            dirname($artisan), $env, $input ? json_encode($input, JSON_THROW_ON_ERROR) : null, 1500);
        $process->run();
        $result = json_decode(trim($process->getOutput()), true);
        if (!$process->isSuccessful() || (in_array($op, ['prepare','repair'], true) && !isset($result['date'], $result['version'], $result['count']))) {
            $reason = $result['error'] ?? '';
            throw new RuntimeException(in_array($reason, ['configuration','credentials','audit','publication'], true) ? $reason : 'worker');
        }
        return $result ?? [];
    }
}
