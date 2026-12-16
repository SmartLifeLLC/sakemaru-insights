<?php

namespace App\Livewire;

use App\Models\ClientSetting;
use App\Support\SakemaruSeries;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Livewire\Component;

class MegaMenu extends Component
{
    public array $menuStructure = [];

    public string $systemDateDisplay = '';

    public string $systemDayOfWeek = '';

    public function mount()
    {
        $this->menuStructure = $this->buildMenuStructure();

        $systemDate = ClientSetting::systemDate();
        $weekdays = ['日', '月', '火', '水', '木', '金', '土'];
        $this->systemDateDisplay = $systemDate ? $systemDate->format('m.d') : '';
        $this->systemDayOfWeek = $systemDate ? $weekdays[$systemDate->dayOfWeek] : '';
    }

    public function render()
    {
        return view('livewire.mega-menu');
    }

    public function getUserMenuItems(): array
    {
        return Filament::getUserMenuItems();
    }

    protected function buildMenuStructure(): array
    {
        $navigation = Filament::getNavigation();

        $structure = [];

        foreach ($navigation as $navGroup) {
            if ($navGroup instanceof NavigationGroup) {
                $items = $navGroup->getItems();

                if (count($items) > 0) {
                    //Groupのないものを表示しない手段
                    if(!$navGroup->getLabel()) continue;
                    $structure[] = [
                        'id' => \Illuminate\Support\Str::slug($navGroup->getLabel() ?? 'default'),
                        'label' => $navGroup->getLabel() ?? '設定',
                        'icon' => 'fa-chart-bar',
                        'groups' => [
                            [
                                'label' => $navGroup->getLabel() ?? 'Menu',
                                'icon' => $this->getIconString($navGroup->getIcon()) ?? 'heroicon-o-chart-bar',
                                'items' => collect($items)->map(fn (NavigationItem $item) => [
                                    'label' => $item->getLabel(),
                                    'url' => $item->getUrl(),
                                    'isActive' => $item->isActive(),
                                    'icon' => $this->getIconString($item->getIcon()),
                                    'openInSplitView' => $item->shouldOpenUrlInNewTab(),
                                ])->toArray(),
                            ],
                        ],
                    ];
                }
            }
        }

        // 酒丸シリーズ（外部システム）のメニューを追加
        $structure[] = $this->buildSakemaruSeriesTab();

        return $structure;
    }

    /**
     * 酒丸シリーズの外部システムメニュータブを構築
     */
    protected function buildSakemaruSeriesTab(): array
    {
        $items = [];
        foreach (SakemaruSeries::current()->links('insights', config('app.url')) as $link) {
            $items[] = $link + [
                'isActive' => false,
                'icon' => null,
                'openInNewTab' => true,
            ];
        }

        return [
            'id' => 'sakemaru_series',
            'label' => '酒丸',
            'icon' => 'fa-box',
            'groups' => [
                [
                    'label' => '酒丸シリーズ',
                    'icon' => 'heroicon-o-arrow-top-right-on-square',
                    'items' => $items,
                ],
            ],
        ];
    }

    protected function getIconString($icon): ?string
    {
        if ($icon === null) {
            return null;
        }

        $iconClass = null;

        if ($icon instanceof \BackedEnum) {
            $iconClass = $icon->value;
        } elseif (is_string($icon)) {
            $iconClass = $icon;
        }

        if (! $iconClass) {
            return null;
        }

        if (str_starts_with($iconClass, 'heroicon-')) {
            return $iconClass;
        }

        if (str_starts_with($iconClass, 'o-') || str_starts_with($iconClass, 's-')) {
            return 'heroicon-'.$iconClass;
        }

        return 'heroicon-o-'.$iconClass;
    }
}
