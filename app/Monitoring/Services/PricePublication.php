<?php

namespace App\Monitoring\Services;

use App\Auth\InsightsWebUsers;
use App\Models\Monitoring\Node;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class PricePublication
{
    public const TTL = 600;

    public function tenant(): int
    {
        return (int) config('price_publication.tenant');
    }

    public function deployment(): string
    {
        return (string) config('monitoring.deployment.id');
    }

    public function nodes(): array
    {
        $nodes = config('price_publication.nodes');
        if (!is_array($nodes) || !$nodes || $this->tenant() <= 0 || $this->deployment() === '') {
            return [];
        }
        foreach ($nodes as $name => $key) {
            if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', (string) $name) || !is_string($key)
                || strlen((string) base64_decode($key, true)) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || base64_encode(base64_decode($key)) !== $key) {
                return [];
            }
        }
        ksort($nodes);
        return count(array_unique($nodes)) === count($nodes) ? $nodes : [];
    }

    public function roster(): string
    {
        return hash('sha256', json_encode($this->nodes(), JSON_THROW_ON_ERROR));
    }

    public function readyConfiguration(): bool
    {
        $expected = array_keys($this->nodes());
        $registered = Node::query()->where('enabled', true)->where('role', 'web')->pluck('node_code')->all();
        sort($registered, SORT_STRING);
        return $expected && $registered === $expected;
    }

    private function requests()
    {
        return DB::connection('monitor_store')->table('monitor_price_requests')
            ->where('deployment', $this->deployment())->where('tenant', $this->tenant());
    }

    public function current(): ?object
    {
        return $this->requests()->first();
    }

    public function eligible(?object $request): bool
    {
        return $request && $request->enabled && $request->roster === $this->roster()
            && ($request->established || $request->requested > time() - 86400) && $this->readyConfiguration();
    }

    public function canManage(?Authenticatable $user): bool
    {
        $access = app(MonitorAccess::class);
        return InsightsWebUsers::allows($user?->email) && $access->can($user, MonitorAccess::VIEW, 'SEARCH')
            && $access->can($user, MonitorAccess::MANAGE, 'SEARCH');
    }

    public function change(bool $enable, ?Authenticatable $user): void
    {
        abort_unless($this->canManage($user), 403);
        if ($enable && !$this->readyConfiguration()) {
            throw new RuntimeException('会社・対象Web・公開鍵の配置設定とノード登録を確認してください。');
        }
        $db = DB::connection('monitor_store');
        $db->transaction(function () use ($db, $enable, $user) {
            $fields = ['generation' => (string) Str::uuid(), 'roster' => $this->roster(),
                'enabled' => $enable, 'requested' => time(), 'established' => false];
            $inserted = $db->table('monitor_price_requests')->insertOrIgnore($fields + [
                'tenant' => $this->tenant(), 'deployment' => $this->deployment()]);
            $request = $this->requests()->lockForUpdate()->firstOrFail();
            if (!$inserted) {
                if ((bool) $request->enabled === $enable && (!$enable || $this->eligible($request))) {
                    return;
                }
                $this->requests()->update($fields);
                $db->table('monitor_price_receipts')->where('generation', $request->generation)->delete();
            }
            app(AuditService::class)->record(app(MonitorAccess::class)->actor($user),
                $enable ? 'price.enable' : 'price.stop', 'standard_prices', $fields['generation'], null,
                ['deployment' => $this->deployment(), 'tenant' => $this->tenant(), 'nodes' => array_keys($this->nodes())]);
        }, 3);
    }

    public function record(object $request, array $body, string $secret): void
    {
        $node = $body['node'];
        $payload = json_encode($body, JSON_THROW_ON_ERROR);
        $signature = base64_encode(sodium_crypto_sign_detached($payload, $secret));
        DB::connection('monitor_store')->transaction(function () use ($request, $node, $payload, $signature) {
            $now = $this->requests()->lockForUpdate()->first();
            if ($now && $now->enabled && $now->generation === $request->generation) {
                DB::connection('monitor_store')->table('monitor_price_receipts')->updateOrInsert(
                    ['generation' => $request->generation, 'node' => $node], compact('payload', 'signature'));
            }
        }, 3);
    }

    public function receipts(object $request, array &$floors = []): array
    {
        $rows = DB::connection('monitor_store')->table('monitor_price_receipts')
            ->where('generation', $request->generation)->get()->keyBy('node');
        $verified = [];
        foreach ($this->nodes() as $node => $key) {
            $row = $rows->get($node);
            $sig = $row ? base64_decode($row->signature, true) : false;
            if (!is_string($sig) || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES
                || !sodium_crypto_sign_verify_detached($sig, $row->payload, base64_decode($key))) {
                continue;
            }
            $data = json_decode($row->payload, true);
            if (($data['deployment'] ?? null) !== $this->deployment() || ($data['tenant'] ?? null) !== $this->tenant()
                || ($data['generation'] ?? null) !== $request->generation || ($data['node'] ?? null) !== $node
                || !is_int($data['seq'] ?? null) || $data['seq'] < max(1, $floors[$key] ?? 0)
                || !is_int($data['at'] ?? null) || $data['at'] > time() + 30 || $data['at'] <= time() - self::TTL) {
                continue;
            }
            $floors[$key] = $data['seq'];
            $verified[$node] = $data;
        }
        return $verified;
    }

    public function agreement(array $receipts): ?array
    {
        if (!$receipts || array_keys($receipts) !== array_keys($this->nodes())) {
            return null;
        }
        $first = reset($receipts);
        $meta = $first['meta'];
        if (!is_array($meta) || !preg_match('/^[a-f0-9]{64}$/D', $meta['version'] ?? '')
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $meta['date'] ?? '') || !is_int($meta['count'] ?? null) || $meta['count'] < 0) {
            return null;
        }
        $until = time() + self::TTL;
        foreach ($receipts as $receipt) {
            if (!in_array($receipt['status'], ['ready','serving'], true) || ($receipt['meta']['version'] ?? null) !== $meta['version']
                || ($receipt['meta']['date'] ?? null) !== $meta['date'] || ($receipt['meta']['count'] ?? null) !== $meta['count']) {
                return null;
            }
            $until = min($until, $receipt['at'] + self::TTL);
        }
        return ['tenant' => $this->tenant(), 'version' => $meta['version'], 'until' => $until];
    }

    public function conflictingDate(array $receipts): ?string
    {
        if (!$receipts || array_keys($receipts) !== array_keys($this->nodes())) {
            return null;
        }
        $versions = [];
        $date = null;
        foreach ($receipts as $r) {
            $meta = $r['meta'];
            if (!in_array($r['status'], ['ready', 'serving'], true)
                || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $meta['date'] ?? '')
                || !preg_match('/^[a-f0-9]{64}$/D', $meta['version'] ?? '') || ($date !== null && $meta['date'] !== $date)) {
                return null;
            }
            $date = $meta['date'];
            $versions[$meta['version']] = true;
        }
        return count($versions) > 1 ? $date : null;
    }

    public function establish(string $generation): void
    {
        $this->requests()->where('generation', $generation)->where('enabled', true)->update(['established' => true]);
    }
}
