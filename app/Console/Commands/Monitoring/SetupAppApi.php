<?php

namespace App\Console\Commands\Monitoring;

use App\Auth\InsightsWebUsers;
use App\Models\User;
use App\Monitoring\AppApi\Access;
use App\Monitoring\AppApi\Pairing;
use App\Monitoring\Services\AuditService;
use App\Monitoring\Services\MonitorAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

final class SetupAppApi extends Command
{
    protected $signature = 'monitor:setup-api {phase : plan, stage, configure, verify, tickets}';

    protected $description = 'アプリAPI監視の初期登録（配備担当の端末専用）';

    private function check(bool $ok, string $reason): void
    {
        if (! $ok) {
            throw new RuntimeException($reason, 572);
        }
    }

    public function handle(): int
    {
        try {
            $d = config('monitoring.deployment');
            $this->check(app()->environment('production') && ! config('app.debug') && config('monitoring.enabled')
                && $d['environment'] === 'production' && $d['check_owner_explicit']
                && is_string($d['id']) && preg_match('/^[a-zA-Z0-9_-]{1,60}$/D', $d['id'])
                && ! in_array($d['id'], ['local-insights', 'local'], true)
                && $d['node_code'] && $d['node_code'] !== 'local' && $d['check_owner_node'],
                '本番環境・監視配置ID・ノード・責任ノード・デバッグ設定を確認してください');
            $db = DB::connection('monitor_store');
            $this->check($db->getDriverName() === 'mysql' && Schema::connection('monitor_store')->hasTable('monitor_secrets')
                && Schema::connection('monitor_store')->hasTable('monitor_sites') && function_exists('sodium_crypto_secretbox'),
                '監視用DB・既存の監視テーブル・sodium を確認してください');
            $owner = $d['node_code'] === $d['check_owner_node'];
            $phase = $this->argument('phase');
            if ($phase === 'plan') {
                $this->line($d['id'].' '.($owner ? 'owner' : 'web'));

                return self::SUCCESS;
            }
            $key = 'meter-config-'.substr(hash('sha256', $d['id'].'/'.$d['environment']), 0, 48);
            $store = $db->table('monitor_secrets')->where('secret_key', $key);
            $sealed = (clone $store)->value('value_encrypted');
            if ($sealed === null) {
                $this->check($phase === 'stage' && $owner, '先に責任ノードで初期設定してください');
                $bundle = $this->createBundle($d);
                $db->transaction(function () use ($db, $key, $bundle) {
                    $db->table('monitor_secrets')->insert(['secret_key' => $key,
                        'value_encrypted' => Crypt::encryptString(json_encode($bundle, JSON_THROW_ON_ERROR)), 'updated_at' => now('UTC')]);
                    $this->audit('configure', 'installation');
                });
            } else {
                $bundle = json_decode(Crypt::decryptString($sealed), true, 8, JSON_THROW_ON_ERROR);
            }
            $this->check($bundle['deployment'] === $d['id'] && $bundle['environment'] === $d['environment'],
                '別の配置の設定です');
            $user = $this->operator($bundle['recovery']);
            $this->check((string) $user->client_id === $bundle['company'], '閲覧者の会社が変更されています');
            if ($phase === 'stage') {
                return self::SUCCESS;
            }
            foreach (['nodes', 'events', 'nonces', 'windows'] as $table) {
                $this->check(Schema::connection('monitor_store')->hasTable('monitor_api_'.$table), '先に責任ノードを更新してください');
            }
            $this->check(Schema::connection('monitor_store')->hasColumns('monitor_api_events', ['mode', 'epoch']),
                '監視テーブルの版を確認してください');
            $host = $bundle['host'];
            unset($bundle['host']);
            $current = config('app_api_monitor');
            if ($phase === 'configure' && $current['scope'] === null) {
                $this->installSettings($bundle);

                return self::SUCCESS;
            }
            ksort($bundle);
            ksort($current);
            // Compare identities, not secrets printed by a diff. Never silently restore old keys.
            $this->check($current === $bundle && Access::configured(), '監視設定に差異があります。既存値は上書きしていません');
            if (in_array($phase, ['configure', 'verify'], true)) {
                return self::SUCCESS;
            }
            $this->check($phase === 'tickets', '不明な処理です');
            if (! $owner) {
                return self::SUCCESS;
            }
            foreach (['1', '2'] as $number) {
                $node = 'api-'.$number;
                $known = $db->table('monitor_api_nodes')->where('source', Access::source($node, 'recovery'))
                    ->where('epoch', $current['nodes'][$node]['epoch'])->whereNotNull('received')->exists();
                if ($known) {
                    $this->info($number.'号機 登録済み');

                    continue;
                }
                $this->check(stream_isatty(STDOUT) && stream_isatty(STDIN), '登録コードは対話端末でのみ発行できます');
                $ticket = $db->transaction(function () use ($node, $number, $host) {
                    $this->audit('issue', $node);

                    return Pairing::issue($number, $host);
                });
                fwrite(STDOUT, $number."号機用（1回・60分有効、転送禁止）\n".$ticket."\n");
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e instanceof RuntimeException && $e->getCode() === 572 ? $e->getMessage() :
                '監視設定を確認できません。DB接続・全ノードのAPP_KEY一致・ファイル権限を確認してください');

            return self::FAILURE;
        }
    }

    private function audit(string $action, string $target): void
    {
        app(AuditService::class)->record(['id' => null, 'name' => 'deployment'], 'api.'.$action, 'app_api', $target, null, null);
    }

    private function operator(string $id): User
    {
        $user = User::query()->find($id);
        $this->check($user && (string) $user->id === $id && (int) $user->client_id > 0 && in_array($user->is_active, [true, 1, '1'], true) &&
            InsightsWebUsers::allows($user->email) && app(MonitorAccess::class)->can($user, MonitorAccess::VIEW, 'APP_API'),
            '有効な算盤の管理者アカウントと閲覧許可を確認してください');

        return $user;
    }

    private function createBundle(array $deployment): array
    {
        $this->check(stream_isatty(STDIN) && stream_isatty(STDOUT), '初回登録には対話端末が必要です');
        $current = config('app_api_monitor');
        $url = config('monitoring.phone.public_base_url') ?: config('app.url');
        $host = parse_url($url, PHP_URL_SCHEME) === 'https' ? parse_url($url, PHP_URL_HOST) : null;
        $host = strtolower(trim((string) $this->ask('APIから接続する算盤のHTTPSホスト名（ドメインのみ）', $host)));
        $this->check(str_contains($host, '.') && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && ! filter_var($host, FILTER_VALIDATE_IP) && ! str_ends_with($host, '.'), '算盤のホスト名が不正です');
        if ($current['scope'] !== null) {
            $this->check(Access::configured() && $current['usage'] === $current['recovery'], '手動設定が不完全です');
            $this->check((string) $this->operator($current['recovery'])->client_id === $current['company'], '既存の閲覧者と会社が一致しません');
            $keys = [];
            foreach ($current['nodes'] as $settings) {
                $this->check((bool) preg_match('/^[a-f0-9]{32}$/D', (string) $settings['epoch']), '既存の世代を確認してください');
                foreach (['usage', 'recovery'] as $stream) {
                    $value = $settings[$stream][0];
                    $this->check(is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value)
                        && ! in_array($value, $keys, true) && ! $settings[$stream][1], '既存の署名鍵を確認してください');
                    $keys[] = $value;
                }
            }

            return $current + ['host' => $host];
        }
        $this->check(! is_file(base_path('.monitor-app-api.json')) && ! preg_match('/^\s*(?:export\s+)?MONITOR_APP_/m', file_get_contents(app()->environmentFilePath())),
            '手動設定に不足があります。既存の設定を確認してください');
        $email = strtolower(trim((string) $this->secret('復元・統計を閲覧するご本人の算盤ログインメール', false)));
        $this->check(InsightsWebUsers::allows($email), '算盤のログイン許可を確認してください');
        $user = User::query()->where('email', $email)->sole();
        $user = $this->operator((string) $user->id);
        $this->check(strtolower($user->email) === $email && $this->confirm('この本人だけに両方の閲覧を許可し、'.$host.' に接続しますか？'),
            '本人確認が完了していません');
        $nodes = [];
        foreach (['api-1', 'api-2'] as $node) {
            $nodes[$node] = ['epoch' => bin2hex(random_bytes(16)), 'usage' => [bin2hex(random_bytes(32)), null],
                'recovery' => [bin2hex(random_bytes(32)), null]];
        }

        return ['host' => $host, 'deployment' => $deployment['id'], 'environment' => $deployment['environment'],
            'company' => (string) $user->client_id, 'usage' => (string) $user->id, 'recovery' => (string) $user->id,
            'scope' => bin2hex(random_bytes(16)), 'nodes' => $nodes];
    }

    private function installSettings(array $bundle): void
    {
        // Keep the existing .env, its owner, links and ACLs untouched.
        $file = base_path('.monitor-app-api.json');
        $this->check(! file_exists($file) && ! is_link($file)
            && ! preg_match('/^\s*(?:export\s+)?MONITOR_APP_/m', file_get_contents(app()->environmentFilePath())),
            '既存の算盤設定に差異があります。上書きしません');
        $contents = json_encode($bundle, JSON_THROW_ON_ERROR);
        $temp = tempnam(dirname($file), '.monitor-app-api-');
        try {
            $this->check($temp && dirname($temp) === dirname($file) && chmod($temp, 0600)
                && file_put_contents($temp, $contents) === strlen($contents) && link($temp, $file),
                '監視設定を保存できません');
        } finally {
            if ($temp && file_exists($temp)) {
                unlink($temp);
            }
        }
    }
}
