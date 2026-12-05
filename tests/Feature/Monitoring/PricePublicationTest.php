<?php

namespace Tests\Feature\Monitoring;

use App\Filament\Monitor\Pages\Nodes;
use App\Models\Monitoring\Check;
use App\Models\Monitoring\Incident;
use App\Models\Monitoring\Notification;
use App\Monitoring\Services\CheckRunner;
use App\Monitoring\Checks\Search\DailyStandardPricesCheck;
use App\Monitoring\Services\CheckContext;
use App\Monitoring\Services\SourceReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

class PricePublicationTest extends MonitoringTestCase
{
    public function test_monitor_observes_each_price_cron_and_has_no_publication_controls(): void
    {
        config(['price_publication.tenant' => 6, 'price_publication.nodes' => ['web1','web2']]);
        $source = $this->createMock(SourceReader::class);
        $rows = [];
        $source->method('select')->willReturnCallback(function ($sql, $bindings) use (&$rows) {
            $this->assertStringStartsWith('SELECT ', $sql);
            return $rows[$bindings[0]] ?? [];
        });
        $check = new DailyStandardPricesCheck;
        $observe = fn ($time) => $check->evaluate(new CheckContext($source, CarbonImmutable::parse($time, 'Asia/Tokyo'), []))->observations;
        $ok = (object) ['status' => 'success', 'generation' => 'same', 'last_success_at' => '2026-12-05 03:40:00', 'last_checked_item_count' => 12];
        $first = 'standard_prices_6_'.sha1('web1');
        $second = 'standard_prices_6_'.sha1('web2');
        $rows[$first] = [$ok];
        $this->assertNull($observe('2026-12-06 04:29:59')[0]->errorCode);
        $this->assertSame('PRICE_SYNC_MISSING', $observe('2026-12-06 04:30:00')[0]->errorCode);
        $rows[$second] = [(object) ['status' => 'failed', 'last_error' => 'audit']];
        $this->assertSame('PRICE_SYNC_FAILED', $observe('2026-12-06 04:00')[1]->errorCode);
        $ok->last_success_at = '2026-12-06 04:32:00';
        $rows[$second] = [$ok];
        foreach ($observe('2026-12-06 04:35') as $observation) {
            $this->assertNull($observation->errorCode);
        }
        $rows[$second] = [clone $ok];
        $rows[$second][0]->generation = 'other';
        $this->assertSame('PRICE_VERSION_MISMATCH', $observe('2026-12-06 04:35')[2]->errorCode);
        $this->assertFalse(method_exists(Nodes::class, 'setPricePublication'));
        $this->assertArrayNotHasKey('monitor:reconcile-prices', Artisan::all());
    }

    public function test_missing_node_generates_a_notification_and_recovery(): void
    {
        $this->bootRegistries();
        $this->useSourceStub();
        config(['price_publication.tenant' => 6, 'price_publication.nodes' => ['web1']]);
        $this->sourceTable('srh_search_sync_states', function ($table) {
            $table->string('name')->primary();
            $table->string('status');
            $table->string('generation');
            $table->dateTime('last_success_at');
            $table->unsignedInteger('last_checked_item_count');
            $table->string('last_error')->nullable();
        });
        $model = Check::query()->where('check_key', 'search.daily_standard_prices')->sole();
        $now = CarbonImmutable::now('Asia/Tokyo')->setTime(5, 0);
        $run = fn ($time, $key) => app(CheckRunner::class)->execute($model, new DailyStandardPricesCheck,
            SourceReader::fromConfig(), $time->utc(), 'SCHEDULE', [], $key);
        $this->assertTrue($run($now, 'daily-price-missing'));
        $incident = Incident::query()->where('error_code', 'PRICE_SYNC_MISSING')->sole();
        $this->assertTrue(Notification::query()->where('incident_id', $incident->id)->where('kind', 'NEW')->exists());
        $this->sourceInsert('srh_search_sync_states', ['name' => 'standard_prices_6_'.sha1('web1'),
            'status' => 'success', 'generation' => 'test', 'last_success_at' => $now->toDateTimeString(), 'last_checked_item_count' => 88]);
        $this->assertTrue($run($now->addMinutes(5), 'daily-price-recovered'));
        $this->assertSame('RECOVERED', $incident->refresh()->observation_state->value);
        $this->assertTrue(Notification::query()->where('incident_id', $incident->id)->where('kind', 'RECOVERY')->exists());
    }
}
