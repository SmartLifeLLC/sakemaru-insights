@use('App\Monitoring\AppApi\Report')
@use('App\Monitoring\AppApi\Vectors')
@php
    $m=$stats['metrics'];
    $certain=$stats['certain'];
    $count=fn($n)=>Report::count($n,$certain);
    $pct=fn($n,$d)=>Report::ratio($n,$d);
    $bar=fn($n,$max)=>$n>=5?round(100*$n/max(1,$max),2):0;
    $groups=['main'=>'主要要求','sync'=>'同期・メニュー','other'=>'その他'];
    $privateMain=Report::sparse($m['ranking']) || Report::sparse([$m['main'],$m['sync'],$m['other']]);
    $privateDays=Report::sparse(array_column($stats['days'],'all'));
    $hideMix=$privateMain || collect($stats['days'])->contains(fn($d)=>Report::sparse([$d['main'],$d['sync'],$d['other']]));
    $series=$hideMix?['all'=>'全応答']:$groups;
    $privateHosts=$breakdown && collect($breakdown['hosts'])->contains(fn($d)=>Report::sparse([$d['all'],$d['unauth'],$d['denied'],$d['limited'],$d['errors']]));
    $privateHours=$breakdown && Report::sparse(array_column($breakdown['hours'],'all'));
    $privateSearch=Report::sparse([$m['exceeded'],$m['empty'],$m['within']-$m['empty']]);
    $privateAnalysis=$privateMain || ($m['quality']['analysis']['protected']??false);
    $rankCount=fn($n)=>$privateMain && $n>=5?'—':$count($n);
    $peak=max(1,max(array_column($stats['days'],'all')));
    $maxSlow=collect($m['quality'])->where('protected',false)->max('slow')?:1;
    $slow=array_sum(array_slice($m['analysis'],12,4));
    $cards=[
        ['全応答',$count($m['all']),'同期などを含む','usage'],
        ['主要要求',$privateMain?'—':$count($m['main']),$privateMain?'内訳を保護':'全体の '.$pct($m['main'],$m['all']),'usage'],
        ['5xx 応答率',Report::ratio($m['errors'],$m['all'],2),$count($m['errors']).' 件 / 全応答','quality'],
        ['分析で1秒超',$privateAnalysis?'—':$pct($slow,$m['analysis'][0]),$privateAnalysis?'内訳を保護':$count($slow).' 件 / 2xx '.$count($m['analysis'][0]).' 件','quality'],
    ];
@endphp
<div class="api-head">
    <h2>直近の完了した7日間</h2>
    <span>{{ array_key_first($stats['days']) }} 〜 {{ array_key_last($stats['days']) }} JST</span>
    <span class="api-pill {{ $certain?'api-good':'api-warn' }}">{{ $certain?'件数照合済み':'受信分のみ・比較保留' }}</span>
</div>
<div class="api-cards">
    @foreach($cards as [$label,$value,$note,$target])
        <button class="api-box" wire:click="$set('tab','{{ $target }}')">{{ $label }} <span class="api-link">↗</span><strong>{{ $value }}</strong><small>{{ $note }}</small></button>
    @endforeach
</div>
<p class="api-note">5分枠　受信 {{ number_format($m['frames']) }} / {{ number_format($stats['expected']) }}　完全収集 {{ $pct($m['full'],$stats['expected']) }}　照合一致 {{ number_format($m['verified']) }}　不一致 {{ $m['mismatch'] }}　計測破棄 {{ $count($m['loss']) }}　
    @if($m['gap']) 送信連番に飛びあり。 @endif
    @if(!$certain) 未着・未照合をゼロとして扱いません。 @endif
    1〜4件は「少数」、逆算できる内訳や母数20未満の比率は「—」。人数や操作数には換算しません。
</p>
@if(!$m['frames'])
    <div class="api-box api-pad">対象期間の利用統計は未着です。送信設定と収集状況をご確認ください。</div>
@else
@if($privateDays)
<p class="api-box api-pad">日別合計に少数を含むため、日別の内訳を非表示にしています。</p>
@else
<section class="api-box" x-data="{table:false, all:true, main:true, sync:true, other:true}">
    <div class="api-head"><h2>日ごとの応答件数</h2>
        @foreach($series as $key=>$name)
            <label><input type="checkbox" x-model="{{ $key }}" class="api-{{ $key }}"> {{ $name }}</label>
        @endforeach
        <button class="btn" x-on:click="table=!table" x-text="table?'グラフ表示':'表で確認'">表で確認</button>
    </div>
    <div class="api-scroll" x-show="!table">
        <div class="api-chart">
            @foreach($stats['days'] as $day=>$d)
                @php
                    $ok=$d['verified']===576;
                    $hint=implode('　',array_map(fn($k)=>$series[$k].' '.Report::count($d[$k],$ok),array_keys($series)));
                @endphp
                <div class="api-day" tabindex="0" aria-label="{{ $day }} {{ $hint }}">
                    <span class="api-tip">{{ $hint }}</span>
                    <b>{{ Report::count($d['all'],$ok) }}{{ $ok?'':'*' }}</b>
                    @foreach(array_reverse($series,true) as $key=>$name)
                        <i x-show="{{ $key }}" class="api-{{ $key }}" style="height:{{ $bar($d[$key],$peak) }}%"></i>
                    @endforeach
                    <small>{{ $day }}</small>
                </div>
            @endforeach
        </div>
    </div>
    <div class="api-scroll" x-show="table" x-cloak><table><thead><tr><th>日付</th>@foreach($series as $k=>$name)<th x-show="{{ $k }}">{{ $name }}</th>@endforeach@if(!$hideMix)<th>全応答</th>@endif<th>照合 / 576枠</th></tr></thead>
        <tbody>@foreach($stats['days'] as $day=>$d)<tr><td>{{ $day }}</td>
        @foreach($series as $k=>$name)<td x-show="{{ $k }}">{{ Report::count($d[$k],$d['verified']===576) }}</td>@endforeach
        @if(!$hideMix)<td>{{ Report::count($d['all'],$d['verified']===576) }}</td>@endif<td>{{ $d['verified'] }}</td></tr>@endforeach</tbody>
    </table></div>
    <p class="api-note">棒上の数字は全区分の合計です。* は未照合を含む日です。@if($hideMix) 少数を含むため区分は非表示です。 @endif</p>
</section>
@endif
@if($tab!=='quality')
<section class="api-box">
    <div class="api-head"><h2>主要要求の利用順</h2><button class="api-link" wire:click="$set('tab','quality')">応答品質を確認 →</button></div>
    <div class="api-scroll"><table class="api-num">
        <thead><tr><th>機能</th><th>応答件数</th><th>主要要求内</th><th>前7日比</th></tr></thead>
        <tbody>@forelse($m['ranking'] as $feature=>$n)
            @php($before=$stats['previous']['ranking'][$feature]??0)
            <tr><td>{{ Report::NAMES[$feature] }}</td>
                <td><span class="api-track"><i style="width:{{ $privateMain?0:$bar($n,max($m['ranking'])) }}%"></i></span>{{ $rankCount($n) }}</td>
                <td>{{ $privateMain?'—':$pct($n,$m['main']) }}</td>
                <td>{{ !$privateMain && $stats['comparable'] && $before>=20 && $n>=20?sprintf('%+.1f%%',100*($n-$before)/$before):'—' }}</td>
            </tr>
        @empty<tr><td colspan="4">主要要求の記録なし</td></tr>@endforelse</tbody>
    </table></div>
</section>
@if($tab==='usage')
<section class="api-box">
    <div class="api-head"><h2>検索の改善候補</h2></div>
    <div class="api-scroll"><table class="api-num"><thead><tr><th>1ページ目の結果</th><th>該当件数</th><th>判定対象</th><th>比率</th></tr></thead>
        <tbody>@foreach([['商品検索 ・ 上限超過',$m['exceeded'],$m['within']+$m['exceeded']],['商品検索 ・ 上限内で0件',$m['empty'],$m['within']],['簡易検索 ・ 0件',$m['quick'][19],$m['quick'][19]+$m['quick'][20]]] as [$name,$n,$den])
        @php($masked=$privateMain || ($loop->last?Report::sparse([$n,$den-$n]):$privateSearch))
        <tr><td>{{ $name }}</td><td>{{ $masked && $n>=5?'—':$count($n) }}</td><td>{{ $masked?'—':$count($den) }}</td><td>{{ $masked?'—':$pct($n,$den) }}</td></tr>@endforeach</tbody>
    </table></div>
    <p class="api-note">上限超過が多いときは絞り込み方法を、0件が多いときは入力条件や検索導線を見直します。</p>
</section>
<section class="api-box"><div class="api-head"><h2>時間帯ごとの負荷</h2>7日合計 ・ JST</div>
    @if($privateHours)<p class="api-note">少数を含むため時間帯の内訳は非表示です。</p>@else
    <div class="api-hours">
        @foreach($breakdown['hours'] as $hour=>$d)
            <div><small>{{ $hour }}時</small><b>{{ Report::count($d['all'],$d['verified']===168) }}</b>
            <span class="api-track"><i style="width:{{ $bar($d['all'],max(array_column($breakdown['hours'],'all'))) }}%"></i></span></div>
        @endforeach
    </div>@endif
</section>
@endif
@else
<section class="api-box">
    <div class="api-head"><h2>1秒を超えた応答の多い順</h2>処理時間は成功応答（2xx）のみ</div>
    <div class="api-scroll"><table class="api-num">
        <thead><tr><th>機能</th><th>2xx</th><th>1秒超</th><th>超過率</th><th>p50 帯</th><th>p95 帯</th><th>5xx / 全件</th></tr></thead>
        <tbody>@forelse(collect($m['quality'])->sortByDesc('slow') as $f=>$q)
            <tr><td>{{ Report::NAMES[$f] }}</td>
            @if($privateMain || $q['protected'])<td colspan="6">少数を含むため内訳を非表示</td>@else
            <td>{{ $count($q['count']) }}</td>
                <td><span class="api-track"><i style="width:{{ $bar($q['slow'],$maxSlow) }}%"></i></span>{{ $count($q['slow']) }}</td>
                <td>{{ $pct($q['slow'],$q['count']) }}</td><td>{{ $q['p50'] }}</td><td>{{ $q['p95'] }}</td><td>{{ $count($q['errors']) }} / {{ $count($q['total']) }}</td>@endif</tr>
        @empty<tr><td colspan="7">主要要求の記録なし</td></tr>@endforelse</tbody>
    </table></div>
    <p class="api-note">p50は半数、p95は95%の応答が収まる境界を含む時間帯です。PHPに到達しなかった要求は含みません。</p>
</section>
<section class="api-box">
    <div class="api-head"><h2>サーバーと認証の内訳</h2>429率 {{ $pct($m['limited'],$m['all']) }}</div>
    <div class="api-scroll"><table class="api-num"><thead><tr><th>対象</th><th>全応答</th><th>401</th><th>403</th><th>429</th><th>5xx</th><th>5xx率</th></tr></thead>
    <tbody>@foreach($breakdown['hosts'] as $host=>$h)
        <tr><td>{{ $loop->iteration }}号機</td>
        @if($privateHosts)<td colspan="6">少数を含むため台別の内訳を非表示</td>@else
        @foreach(['all','unauth','denied','limited','errors'] as $k)<td>{{ Report::count($h[$k],$h['verified']===2016) }}</td>@endforeach
        <td>{{ $pct($h['errors'],$h['all']) }}</td>@endif</tr>
    @endforeach
    @foreach(['login'=>'ログイン','refresh'=>'認証更新'] as $f=>$name)
        @php($total=Vectors::total($m[$f]))
        <tr><td>{{ $name }}</td>@if(Report::sparse(array_slice($m[$f],0,7)))<td colspan="6">少数を含むため内訳を非表示</td>@else<td>{{ $count($total) }}</td>@foreach([1,2,3,5] as $i)<td>{{ $count($m[$f][$i]) }}</td>@endforeach<td>{{ $pct($m[$f][5],$total) }}</td>@endif</tr>
    @endforeach</tbody></table></div>
    <p class="api-note">ログイン2xx率 {{ $pct($m['login'][0],Vectors::total($m['login'])) }}　
        認証更新の非2xx率 {{ $pct(Vectors::total($m['refresh'])-$m['refresh'][0],Vectors::total($m['refresh'])) }}　
        401には未判別の監視通信が含まれる場合があります。</p>
    @if($changes)
        <div class="api-head"><h2>期間内の反映・復元</h2>直近12件</div>
        @foreach($changes as $e)<p class="api-note">{{ Report::time($e['at']) }}　{{ $e['node'] }}　{{ Report::MODES[$e['mode']] }}　{{ Report::RESULTS[$e['outcome']] }}</p>@endforeach
    @endif
</section>
@endif
@endif
