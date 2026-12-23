@use('App\Monitoring\AppApi\Access')
@use('App\Monitoring\AppApi\Report')
@use('App\Filament\Monitor\Pages\AppApi')
@php
    $servers = Access::can('recovery') ? Report::nodes(true) : [];
    $stats = Access::can('usage') ? Report::timeSeries($this->period) : null;
    $known = $servers && collect($servers)->every(fn($n)=>$n['fresh'] && $n['s']['permit']!=='unknown');
    $allowed = count(array_filter($servers,fn($n)=>$n['fresh'] && $n['s']['permit']==='allowed'));
    $m = $stats['metrics']??null;
@endphp
<div class="api-view">
    <a href="{{ AppApi::getUrl() }}" class="api-summary">
        <div><strong>アプリAPI</strong><small>本人限定 ・ {{ $pname }}</small></div>
        @if($servers)
            <div><small>公開許可</small><b>{{ $known ? $allowed.' / 2台' : '未確認' }}</b></div>
            <div><small>最終観測（2台の早い方）</small><b>{{ Report::time(min(array_map(fn($n)=>$n['s']['at']??0,$servers))) }}</b></div>
        @endif
        @if($m)
            <div><small>全応答 ・ {{ $stats['certain'] ? '照合済み' : '受信分のみ' }}</small><b>{{ Report::count($m['all'],$stats['certain']) }}</b></div>
            <div><small>5xx 応答率</small><b>{{ Report::ratio($m['errors'],$m['all'],2) }}</b></div>
            <div><small>分析で1秒超</small><b>{{ Report::ratio(array_sum(array_slice($m['analysis'],12,4)),$m['analysis'][0]) }}</b></div>
        @endif
        <b class="api-link">アプリAPIへ →</b>
    </a>
</div>
