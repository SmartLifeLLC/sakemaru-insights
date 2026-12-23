<?php

namespace App\Filament\Monitor\Pages;

use App\Filament\Monitor\MonitorPage;
use App\Monitoring\AppApi\Access;
use App\Monitoring\AppApi\Report;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

class AppApi extends MonitorPage
{
    protected static ?string $title = 'アプリAPI';

    protected static ?string $slug = 'app-api';

    protected static string $navKey = 'app-api';

    protected static string $description = '公開許可・復元記録とAPIの利用状況。外部からの到達状況は別に確認してください。';

    protected string $view = 'monitor.pages.app-api';

    #[Url]
    public string $tab = '';

    public string $node = '';

    public string $result = '';

    #[Locked]
    public int $offsetPage = 0;

    #[Locked]
    public ?int $selected = null;

    public static function canAccess(): bool
    {
        return Access::can('recovery') || Access::can('usage');
    }

    public function mount(): void
    {
        Access::guard(self::canAccess());
        if (! $this->tab) {
            $this->tab = array_key_first($this->sections());
        }
        Access::guard(isset($this->sections()[$this->tab]));
        Access::audit('view', $this->tab);
    }

    public function sections(): array
    {
        return (Access::can('recovery') ? ['overview' => '概要', 'recovery' => '復元記録'] : [])
            + (Access::can('usage') ? ['usage' => '利用状況', 'quality' => '品質'] : []);
    }

    public function updated($name): void
    {
        $this->selected = null;
        $this->offsetPage = 0;
        if ($name === 'tab' && isset($this->sections()[$this->tab])) {
            Access::audit('view', $this->tab);
        }
    }

    public function move(int $step): void
    {
        abort_unless(Access::can('recovery') && in_array($step, [-1, 1], true), 403);
        $this->offsetPage = max(0, min(500, $this->offsetPage + $step));
    }

    public function inspect(int $id): void
    {
        Access::guard(Access::can('recovery'));
        Report::detail($id);
        Access::audit('detail', (string) $id);
        $this->selected = $id;
    }

    public function closeDetail(): void
    {
        $this->selected = null;
    }

    protected function getViewData(): array
    {
        $tabs = $this->sections();
        Access::guard(isset($tabs[$this->tab]));

        return ['tabs' => $tabs, 'nodes' => in_array($this->tab, ['overview', 'recovery']) ? Report::nodes() : [],
            'boots' => $this->tab === 'recovery' ? Report::recoveryStats() : null,
            'history' => $this->tab === 'recovery' ? Report::history($this->node, $this->result, $this->offsetPage) : null,
            'detail' => $this->selected ? Report::detail($this->selected) : null,
            'breakdown' => in_array($this->tab, ['usage', 'quality']) ? Report::breakdown() : null,
            'changes' => $this->tab === 'quality' && isset($tabs['recovery']) ? Report::changes() : [],
            'stats' => isset($tabs['usage']) && $this->tab !== 'recovery' ? Report::timeSeries() : null];
    }
}
