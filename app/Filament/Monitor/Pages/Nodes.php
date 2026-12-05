<?php

namespace App\Filament\Monitor\Pages;

use App\Filament\Monitor\MonitorPage;
use App\Monitoring\Resources\NodeSeries;
use App\Monitoring\Services\PricePublication;
use App\Monitoring\Services\MonitorAccess;
use Livewire\Attributes\Url;

/** ノード一覧（v2 第5章 / 第6.3）。ノードは各サーバーの .env で自己登録される（画面から追加しない）。 */
class Nodes extends MonitorPage
{
    protected static ?string $title = 'ノード';

    protected static ?string $slug = 'nodes';

    protected static string $navKey = 'nodes';

    protected static string $description = 'サーバーごとの CPU・メモリ・ディスク・負荷。ノードは各サーバーの .env（MONITOR_NODE_CODE）から自動登録されます。';

    protected string $view = 'monitor.pages.nodes';

    /** 表示範囲（AWS のモニタリングと同じ段階: 1h / 3h / 12h / 1d / 3d / 1w） */
    #[Url]
    public string $range = '1d';

    public function setRange(string $r): void
    {
        $this->range = isset(NodeSeries::LABELS[$r]) ? $r : '1d';
    }

    public function setPricePublication(bool $enabled): void
    {
        $control = app(PricePublication::class);
        abort_unless($control->canManage(auth()->user()), 403);
        if ($enabled && !$control->readyConfiguration()) {
            $this->fail('会社・対象Web・公開鍵の設定とノード登録を確認してください。');
            return;
        }
        $control->change($enabled, auth()->user());
        $this->ok($enabled ? '対象Webに標準価格索引の発行を依頼しました。' : '対象Webに価格公開の停止を依頼しました。');
    }

    public function pricePublication(): ?array
    {
        $control = app(PricePublication::class);
        if (!$control->tenant() || !$this->can(MonitorAccess::VIEW, 'SEARCH')) {
            return null;
        }
        $request = $control->current();
        $receipts = $request ? $control->receipts($request) : [];
        $eligible = $control->eligible($request);
        return ['tenant' => $control->tenant(), 'nodes' => array_keys($control->nodes()),
            'enabled' => (bool) $request?->enabled, 'eligible' => $eligible,
            'configured' => $control->readyConfiguration(), 'receipts' => $receipts,
            'manage' => $control->canManage(auth()->user())];
    }

    /** @return array<int,array<string,mixed>> */
    public function rows(): array
    {
        return \App\Monitoring\Resources\NodeOverview::rows($this->range);
    }
}
