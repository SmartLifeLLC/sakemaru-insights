<?php

namespace Tests\Feature\Monitoring;

use App\Filament\Monitor\Pages\Nodes;
use App\Monitoring\Services\PricePublication;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

class PricePublicationTest extends MonitoringTestCase
{
    private array $secrets = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!Schema::connection('monitor_store')->hasTable('monitor_price_requests')) {
            (require database_path('migrations/2026_12_06_000001_create_monitor_price_publication.php'))->up();
        }
        $db = DB::connection('monitor_store');
        config(['monitoring.deployment.id' => 'price-test-'.\Illuminate\Support\Str::uuid()]);
        $keys = [];
        foreach (['web1','web2'] as $node) {
            $pair = sodium_crypto_sign_keypair();
            $keys[$node] = base64_encode(sodium_crypto_sign_publickey($pair));
            $this->secrets[$node] = sodium_crypto_sign_secretkey($pair);
            $db->table('monitor_nodes')->insert(['node_code' => $node, 'display_name' => $node, 'role' => 'web', 'enabled' => true]);
        }
        config(['price_publication.nodes' => $keys, 'price_publication.tenant' => 6,
            'monitoring.permissions' => array_replace(config('monitoring.permissions'), ['monitor.manage' => ['ops@example.com@sites:SEARCH']])]);
    }

    public function test_operator_changes_the_company_request_only_once_and_can_stop_and_restart(): void
    {
        $this->actingAs($this->user());
        Filament::setCurrentPanel(Filament::getPanel('monitor'));
        $page = Livewire::test(Nodes::class)->assertSee('標準価格の自動発行を有効にする')->call('setPricePublication', true)->assertSee('Webの応答待ち');
        $control = app(PricePublication::class);
        $first = $control->current();
        $page->call('setPricePublication', true);
        $this->assertSame($first->generation, $control->current()->generation);
        $db = DB::connection('monitor_store');
        $this->assertEquals(1, $db->table('monitor_audit_events')->where('action', 'price.enable')->count());
        $db->table('monitor_price_requests')->where('generation', $first->generation)->update(['requested' => time() - 86401]);
        $this->assertFalse($control->eligible($control->current()));
        $page->call('setPricePublication', true);
        $this->assertNotSame($first->generation, $control->current()->generation);
        $page->call('setPricePublication', false)->assertSee('停止中');
        $this->assertFalse($control->eligible($control->current()));
    }

    public function test_a_session_without_the_search_management_permission_cannot_enable(): void
    {
        $this->actingAs($this->user());
        Filament::setCurrentPanel(Filament::getPanel('monitor'));
        config(['monitoring.permissions' => array_replace(config('monitoring.permissions'), ['monitor.manage' => ['ops@example.com@sites:WMS']])]);
        Livewire::test(Nodes::class)->assertDontSee('標準価格の自動発行を有効にする')->call('setPricePublication', true)->assertForbidden();
        $this->assertNull(app(PricePublication::class)->current());
    }

    public function test_repair_requires_distinct_content_on_the_same_business_day_for_every_node(): void
    {
        $control = app(PricePublication::class);
        $r = ['status' => 'ready', 'meta' => ['date' => '2026-12-01', 'version' => str_repeat('a', 64), 'count' => 0]];
        $this->assertNull($control->conflictingDate(['web1' => $r]));
        $this->assertNull($control->conflictingDate(['web1' => $r, 'web2' => $r]));
        $b = $r;
        $b['meta']['version'] = str_repeat('b', 64);
        $this->assertSame('2026-12-01', $control->conflictingDate(['web1' => $r, 'web2' => $b]));
        $b['meta']['date'] = '2026-12-02';
        $this->assertNull($control->conflictingDate(['web1' => $r, 'web2' => $b]));
    }

    public function test_quorum_rejects_partial_stale_future_wrong_signature_version_and_replay(): void
    {
        $control = app(PricePublication::class);
        $control->change(true, $this->user());
        $request = $control->current();
        $body = ['deployment' => $control->deployment(), 'tenant' => 6, 'generation' => $request->generation, 'seq' => 4,
            'at' => time(), 'status' => 'ready', 'meta' => ['date' => '2026-12-01', 'count' => 42, 'version' => str_repeat('b', 64)]];
        $control->record($request, $body + ['node' => 'web1'], $this->secrets['web1']);
        $floors = [];
        $this->assertNull($control->agreement($control->receipts($request, $floors)));
        $b = $body + ['node' => 'web2'];
        foreach ([['at' => time()-601], ['at' => time()+31], ['generation' => 'wrong'], ['tenant' => 7], ['status' => 'audit'],
            ['meta' => array_replace($b['meta'], ['version' => str_repeat('c', 64)])]] as $change) {
            $control->record($request, array_replace($b, $change), $this->secrets['web2']);
            $this->assertNull($control->agreement($control->receipts($request, $floors)));
        }
        $control->record($request, $b, $this->secrets['web1']);
        $this->assertNull($control->agreement($control->receipts($request, $floors)));
        $control->record($request, $b, $this->secrets['web2']);
        $this->assertSame($b['meta']['version'], $control->agreement($control->receipts($request, $floors))['version']);
        $control->record($request, array_replace($b, ['seq' => 3]), $this->secrets['web2']);
        $this->assertNull($control->agreement($control->receipts($request, $floors)));
        DB::connection('monitor_store')->table('monitor_nodes')->where('node_code', 'web2')->update(['enabled' => false]);
        $this->assertFalse($control->eligible($request));
    }
}
