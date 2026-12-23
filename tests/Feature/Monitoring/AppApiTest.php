<?php

namespace Tests\Feature\Monitoring;

use App\Filament\Monitor\Pages\AppApi;
use App\Filament\Monitor\Pages\Dashboard;
use App\Monitoring\AppApi\Access;
use App\Monitoring\AppApi\Pairing;
use App\Monitoring\AppApi\Report;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

class AppApiTest extends MonitoringTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::connection('monitor_store')->hasTable('monitor_api_nodes')) {
            (require database_path('migrations/2026_12_23_000001_create_monitor_api.php'))->up();
        }
        $this->withoutVite();
        $user = $this->user();
        $user->client_id = 6;
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('monitor'));
        config(['app_api_monitor' => [
            'company' => '6', 'deployment' => 'test-monitor', 'environment' => 'test',
            'usage' => (string) $user->id, 'recovery' => (string) $user->id,
            'scope' => bin2hex(random_bytes(8)),
            'nodes' => ['api-1' => ['epoch' => str_repeat('e', 32), 'usage' => [str_repeat('b', 64)], 'recovery' => [str_repeat('a', 64)]],
                'api-2' => ['epoch' => str_repeat('f', 32), 'usage' => [null], 'recovery' => [null]]],
        ], 'monitoring.deployment.id' => 'test-monitor', 'monitoring.deployment.environment' => 'test', 'auth.insights_allowed_emails' => [$user->email]]);
    }

    public function test_managed_file_is_private_and_preserves_explicit_revocation(): void
    {
        $dir = sys_get_temp_dir().'/monitor-test-'.bin2hex(random_bytes(12));
        $file = $dir.'/.monitor-app-api.json';
        $config = $dir.'/config/app_api_monitor.php';
        mkdir($dir.'/config', 0700, true);
        try {
            copy(config_path('app_api_monitor.php'), $config);
            $saved = config('app_api_monitor');
            $saved['usage'] = null;
            file_put_contents($file, json_encode($saved, JSON_THROW_ON_ERROR));
            chmod($file, 0640);
            $this->assertSame($saved, require $config);
            chmod($file, 0644);
            clearstatcache(true, $file);
            $this->assertNull((require $config)['scope']);
        } finally {
            unlink($file);
            unlink($config);
            rmdir($dir.'/config');
            rmdir($dir);
        }
    }

    private function sendFrames(string $stream, array $records, ?string $nonce = null, ?string $secret = null, bool $probe = false)
    {
        $path = '/internal/monitor/app-api/v1/'.$stream;
        $stamp = now()->timestamp;
        $nonce ??= bin2hex(random_bytes(16));
        $key = 'api-1-'.$stream;
        $raw = json_encode(($probe ? ['probe' => true] : []) + ['scope' => config('app_api_monitor.scope'), 'epoch' => config('app_api_monitor.nodes.api-1.epoch'), 'records' => $records]);
        $sig = hash_hmac('sha256', implode("\n", ['v1', $key, $stamp, $nonce, 'POST', $path, $raw]), $secret ?? config('app_api_monitor.nodes.api-1.'.$stream.'.0'));

        return $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_METER_TIME' => $stamp,
            'HTTP_X_METER_NONCE' => $nonce, 'HTTP_X_METER_KEY' => $key, 'HTTP_X_METER_SIGNATURE' => $sig], $raw);
    }

    private function usage(int $n): array
    {
        $v = array_fill(0, 21, 0);
        $v[0] = $v[12] = $v[17] = $n;

        return ['at' => now('Asia/Tokyo')->startOfDay()->timestamp - 300, 'seq' => 1, 'kind' => 'usage', 'revision' => 1, 'full' => true,
            'loss' => 0, 'check' => 'match', 'rows' => [[str_repeat('a', 40), 'catalog', $v]]];
    }

    public function test_ingest_is_signed_replay_safe_and_replaces_complete_windows_only(): void
    {
        $r = $this->usage(27);
        $nonce = bin2hex(random_bytes(16));
        $this->sendFrames('usage', [$r], null, 'wrong')->assertUnauthorized();
        $this->sendFrames('usage', [$r + ['unexpected' => 'discard']])->assertStatus(422);
        $this->sendFrames('usage', [$r], $nonce)->assertOk()->assertExactJson(['accepted' => true]);
        $this->sendFrames('usage', [$r], $nonce)->assertUnauthorized();
        $this->sendFrames('usage', [$r])->assertOk();
        $this->sendFrames('usage', [$this->usage(48)])->assertStatus(409);
        $this->sendFrames('usage', [['revision' => 2, 'full' => false, 'rows' => []] + $r])->assertStatus(409);
        $this->sendFrames('usage', [['revision' => 2] + $this->usage(31)])->assertOk();
        $stats = Report::timeSeries();
        $this->assertSame(31, $stats['metrics']['all']);
        $this->assertSame(31, $stats['metrics']['empty']);
        $this->assertFalse($stats['comparable']);
        $this->assertSame(3, DB::connection('monitor_store')->table('monitor_api_windows')->where('source', Access::source('api-1', 'usage'))->count());
    }

    public function test_boot_requires_terminal_proof_and_survives_epoch_rollover(): void
    {
        $base = ['boot' => str_repeat('c', 32), 'at' => now()->timestamp];
        $event = $base + ['kind' => 'event', 'mode' => 'boot', 'attempt' => str_repeat('d', 32), 'manifest' => str_repeat('a', 64), 'revision' => str_repeat('b', 40), 'duration' => 10];
        $s = $base + ['kind' => 'state', 'seq' => 1, 'registration' => 'absent', 'running' => null, 'manifest' => null, 'checked' => null, 'uptime' => 240,
            'timer' => 'enabled_active', 'service' => 'inactive', 'permit' => 'allowed', 'loss' => 0];
        $this->sendFrames('recovery', [$s])->assertOk();
        $this->sendFrames('recovery', [['seq' => 2] + $s])->assertOk();
        $this->sendFrames('recovery', [$s])->assertStatus(409);
        $this->assertTrue(Report::nodes()['api-1']['fresh']);
        $s['seq'] = 2;
        $guard = ['seq' => 1, 'phase' => 'guard', 'outcome' => 'step'] + $event;
        $verified = ['seq' => 2, 'phase' => 'verified', 'outcome' => 'verified'] + $event;
        $this->sendFrames('recovery', [$guard, $verified])->assertOk();
        $this->assertSame('実行結果未確認', Report::nodes()['api-1']['result']);
        $cleanup = ['mode' => 'cleanup', 'phase' => 'cleanup'] + $event;
        $this->sendFrames('recovery', [['seq' => 3, 'outcome' => 'unit_ok'] + $cleanup, ['seq' => 4, 'outcome' => 'unit_final'] + $cleanup])->assertOk();
        $node = Report::nodes()['api-1'];
        $this->assertSame('復元成功', $node['result']);
        Livewire::test(AppApi::class)->assertSee('復元成功')->call('inspect', $node['eventId'])->assertSee('公開検証完了')->call('closeDetail');
        $this->sendFrames('recovery', [['permit' => 'absent'] + $s])->assertStatus(409);
        $this->assertFalse(Report::nodes()['api-1']['fresh']);
        config(['app_api_monitor.nodes.api-1.epoch' => str_repeat('f', 32)]);
        $this->sendFrames('recovery', [$s])->assertOk();
        $this->assertSame('登録なし', Report::nodes()['api-1']['result']);
        $this->assertCount(4, Report::detail($node['eventId'])['records']);
    }

    public function test_period_edges_cover_each_response_once_and_corrections_invalidate(): void
    {
        $at = now('Asia/Tokyo')->startOfDay()->timestamp;
        $r = $this->usage(25);
        foreach ([-90000, -300, 0] as $offset) {
            if ($at + $offset + 300 <= now()->timestamp) {
                $this->sendFrames('usage', [['at' => $at + $offset] + $r])->assertOk();
            }
        }
        $this->assertSame(50, Report::timeSeries()['metrics']['all']);
        $expected = now()->timestamp - $at >= 300 ? 75 : 50;
        foreach (['7d', '30d'] as $period) {
            $this->assertSame($expected, Report::timeSeries($period)['metrics']['all']);
        }
        $this->sendFrames('usage', [['revision' => 2] + $this->usage(40)])->assertOk();
        $this->assertSame(65, Report::timeSeries()['metrics']['all']);
        $this->assertSame($expected + 15, Report::timeSeries('30d')['metrics']['all']);
    }

    public function test_sparse_siblings_and_bar_metadata_are_hidden(): void
    {
        $r = $this->usage(99);
        $r['rows'][] = ['', 'detail', $this->usage(1)['rows'][0][2]];
        $r['rows'][1][2][17] = 0;
        $this->sendFrames('usage', [$r])->assertOk();
        $ui = Livewire::test(AppApi::class)->assertSee('少数')->assertSee('内訳を保護');
        $this->assertStringNotContainsString('>99<', $ui->html());
        $this->assertStringNotContainsString('height:99%', $ui->html());
        $ui->set('tab', 'quality')->assertSee('少数を含むため内訳を非表示');
        $ui->set('tab', 'usage')->assertDontSee('99 件');
    }

    public function test_boundary_and_credential_separation(): void
    {
        $this->call('POST', '/internal/monitor/app-api/v1/usage', [], [], [], ['CONTENT_TYPE' => 'application/json'], str_repeat('x', 98305))->assertStatus(413);
        config(['app_api_monitor.nodes.api-2.usage' => [str_repeat('b', 64)]]);
        $this->sendFrames('usage', [$this->usage(3)])->assertForbidden();
        config(['app_api_monitor.company' => true]);
        $this->assertFalse(AppApi::canAccess());
    }

    public function test_views_tabs_and_revocation(): void
    {
        $this->sendFrames('usage', [$this->usage(33)])->assertOk();
        $response = $this->get('/monitor/app-api')->assertOk()->assertSee('サーバーの現況');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        Livewire::test(Dashboard::class)->assertSee('アプリAPIへ');
        $view = Livewire::test(AppApi::class)->assertSee('主要要求の利用順')
            ->set('tab', 'usage')->assertSee('検索の改善候補')->assertSee('時間帯ごとの負荷')
            ->set('tab', 'quality')->assertSee('p95 帯')->assertSee('1000超〜2000 ms')
            ->set('tab', 'recovery')->assertSee('復元と登録の履歴');
        config(['app_api_monitor.recovery' => null]);
        $view->call('$refresh')->assertForbidden();
        Livewire::test(AppApi::class)->assertDontSee('サーバーの現況')->call('inspect', 1)->assertForbidden();
        config(['app_api_monitor.usage' => null]);
        $this->get('/monitor/app-api')->assertForbidden();
        Livewire::test(Dashboard::class)->assertDontSee('アプリAPIへ')->assertDontSee('アプリAPI');
    }

    public function test_pairing_is_https_single_use_scoped_and_opaque(): void
    {
        config(['app.debug' => false]);
        $url = '/internal/monitor/app-api/v1/pair';
        $call = fn ($raw, $tls = true) => $this->call('POST', ($tls ? 'https' : 'http').'://localhost'.$url, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], $raw);
        $issue = fn () => hex2bin(substr(Pairing::issue('1', 'monitor.example.org'), 5, 64));
        $key = $issue();
        $raw = 'api-1 '.hash('sha256', $key);
        $call($raw, false)->assertForbidden();
        $call(str_replace('api-1', 'api-2', $raw))->assertForbidden();
        $call('api-1 '.str_repeat('0', 64))->assertForbidden();
        config(['app_api_monitor.nodes.api-1.epoch' => str_repeat('d', 32)]);
        $call($raw)->assertForbidden();
        config(['app_api_monitor.nodes.api-1.epoch' => str_repeat('e', 32)]);
        $res = $call($raw)->assertOk();
        $this->assertStringContainsString('no-store', $res->headers->get('cache-control'));
        $box = base64_decode($res->getContent(), true);
        $this->assertFalse(sodium_crypto_secretbox_open(substr($box, 24), substr($box, 0, 24), random_bytes(32)));
        $cfg = json_decode(sodium_crypto_secretbox_open(substr($box, 24), substr($box, 0, 24), $key), true);
        $this->assertSame('1', $cfg['node']);
        $this->assertSame(str_repeat('a', 64), $cfg['recovery']);
        $this->assertSame(str_repeat('b', 64), $cfg['usage']);
        $this->assertSame('monitor.example.org', $cfg['host']);
        $call($raw)->assertForbidden();
        $previous = $issue();
        $key = $issue();
        $call('api-1 '.hash('sha256', $previous))->assertForbidden();
        $q = DB::connection('monitor_store')->table('monitor_secrets')->where('secret_key', Pairing::ticketKey('api-1'));
        $ticket = json_decode(Crypt::decryptString($q->value('value_encrypted')), true);
        $ticket['until'] = time() - 1;
        $q->update(['value_encrypted' => Crypt::encryptString(json_encode($ticket))]);
        $call('api-1 '.hash('sha256', $key))->assertForbidden();
    }

    public function test_probes_authenticate_without_adding_records(): void
    {
        foreach (['recovery', 'usage'] as $stream) {
            $this->sendFrames($stream, [], probe: true)->assertOk();
            $this->sendFrames($stream, [], secret: 'wrong', probe: true)->assertUnauthorized();
            $this->sendFrames($stream, [])->assertStatus(422);
            $this->sendFrames($stream, [$this->usage(10)], probe: true)->assertStatus(422);
        }
        $this->assertSame(0, Report::timeSeries()['metrics']['frames']);
        $this->assertFalse(Report::nodes()['api-1']['fresh']);
        $this->assertCount(0, Report::history('', '', 0)['records']);
        $this->artisan('monitor:setup-api plan')->assertFailed();
    }
}
