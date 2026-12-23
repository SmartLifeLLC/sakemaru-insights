@use('App\Monitoring\AppApi\Report')
@php
    $allowed=collect($nodes)->filter(fn($n)=>$n['fresh'] && $n['s']['permit']==='allowed')->count();
    $known=collect($nodes)->every(fn($n)=>$n['fresh'] && $n['s']['permit']!=='unknown');
    $versions=array_unique(array_filter(array_map(fn($n)=>$n['fresh']?($n['s']['running']??null):null,$nodes)));
    $headings=['サーバー','公開許可','稼働版','次回登録版','台帳','タイマー','今回の起動での復元','最終観測'];
@endphp
<section class="api-box">
    <div class="api-head"><h2>サーバーの現況</h2>
        <span class="api-pill {{ $known&&$allowed===2?'api-good':'' }}">{{ $known ? "公開許可 {$allowed} / 2台" : '公開状態未確認' }}</span>
        @if($tab==='overview')<button class="api-link" wire:click="$set('tab','recovery')">復元記録 →</button>@endif
    </div>
    <div class="api-scroll">
    <table class="api-state"><thead><tr>@foreach($headings as $heading)<th>{{ $heading }}</th>@endforeach</tr></thead>
    <tbody>
    @foreach($nodes as $alias=>$node)
        @php
            $s=$node['s'];
            $fresh=$node['fresh'];
            $last=$node['last'];
            $timer=['enabled_active'=>'有効・作動中','enabled_inactive'=>'有効・待機中','disabled'=>'無効・要確認','unknown'=>'未確認'];
        @endphp
        <tr>
            <td>{{ $loop->iteration }}号機</td>
            <td data-label="公開許可"><span class="api-pill {{ $fresh && $s['permit']==='allowed'?'api-good':'' }}">{{ !$s?'未取得':(!$fresh?'収集断':(['allowed'=>'✓ あり','absent'=>'許可なし','unknown'=>'未確認'][$s['permit']])) }}</span></td>
            <td data-label="稼働版">{{ $fresh?mb_substr($s['running']??'—',0,12):'—' }}</td>
            <td data-label="次回登録版">{{ $fresh?mb_substr($s['registered']??(['unknown'=>'未照合','absent'=>'登録なし','invalid'=>'登録異常'][$s['registration']]??'—'),0,12):'—' }}</td>
            <td data-label="台帳">
                @if($fresh && isset($s['approved'],$s['manifest']))
                    <span class="api-pill {{ $node['match']?'api-good':'api-warn' }}">{{ $node['match']?'✓ 一致':'不一致' }}</span>
                    <small>{{ Report::time($s['checked']) }}</small>
                @else 未照合 @endif
            </td>
            <td data-label="タイマー">{{ $fresh?$timer[$s['timer']]:'—' }}</td>
            <td data-label="今回の起動">
                @if(!$fresh) 未確認
                @elseif($node['eventId'])
                    <button class="api-link {{ $node['result']==='復元失敗'?'api-bad':'' }}" wire:click="inspect({{ $node['eventId'] }})">{{ $node['result'] }} →</button>
                @else {{ $node['result'] }} @endif
                @if($last)<small>最終成功 {{ substr($last['revision'],0,10) }} ・ {{ Report::time($last['at']) }}</small>@endif
                @if($fresh && isset($s['running']) && !isset($last['current']))<small>現行版は実績未確認</small>@endif
            </td>
            <td data-label="最終観測">{{ Report::time($s['at']??null) }}<small>受信 {{ Report::time($node['received']) }}</small></td>
        </tr>
    @endforeach
    </tbody></table>
    </div>
    @if(count($versions)>1)<p class="api-note api-warn">2台の稼働版が異なります。切り替え状況を確認してください。</p>@endif
    @foreach($nodes as $n)
        @if($n['result']==='復元失敗' || ($n['s']['service']??'')==='failed')
            <p class="api-note api-bad">{{ $loop->iteration }}号機　復元失敗・閉鎖未確認。現地で確認してください。</p>
        @elseif(($n['s']['loss']??0)>0)
            <p class="api-note api-warn">{{ $loop->iteration }}号機　記録に欠落があります。</p>
        @endif
    @endforeach
    <p class="api-note">有効・待機中は登録直後の正常な状態です。登録と再起動後の復元成功は別々に確認します。</p>
</section>
