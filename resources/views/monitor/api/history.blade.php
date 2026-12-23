@use('App\Monitoring\AppApi\Report')
<section class="api-box">
    <div class="api-head"><h2>直近30日の起動時復元</h2>観測できた起動のうち、対象が確定して15分経過したもの</div>
    @if($boots && $boots['total'])
        <div class="api-head">
            @foreach(['success'=>'成功確認','known'=>'結果把握'] as $key=>$name)
                <strong>{{ $name }}　{{ $boots[$key] }} / {{ $boots['total'] }} 回（{{ number_format($boots[$key]*100/$boots['total'],1) }}%）</strong>
            @endforeach
            未確認 {{ $boots['total']-$boots['known'] }} 回
        </div>
    @else
        <p class="api-note">{{ $boots?'対象の起動は未観測です。':'記録が集計上限を超えたため集計を保留しています。' }}</p>
    @endif
    @if($boots && $boots['unknown'])<p class="api-note">対象不明 {{ $boots['unknown'] }} 回は分母に含みません。</p>@endif
</section>
<section class="api-box">
    <div class="api-head"><h2>復元と登録の履歴</h2>
        <select wire:model.live="node" aria-label="対象"><option value="">両方の台</option><option value="api-1">1号機</option><option value="api-2">2号機</option></select>
        <select wire:model.live="result" aria-label="結果"><option value="">全結果</option>@foreach(Report::RESULTS as $value=>$name)<option value="{{ $value }}">{{ $name }}</option>@endforeach</select>
    </div>
    <div class="api-scroll" tabindex="0"><table>
    <thead><tr><th>発生日時（JST）</th><th>台</th><th>操作</th><th>対象版</th><th>段階</th><th>記録</th><th>経過</th><th>受信遅延</th></tr></thead>
    <tbody>
    @forelse ($history['records'] as $r)
        <tr><td><button class="api-link" wire:click="inspect({{ $r['id'] }})">{{ Report::time($r['at']) }} →</button></td>
            <td>{{ $r['node']==='api-1'?'1号機':'2号機' }}</td><td>{{ Report::MODES[$r['mode']??'']??'定期観測' }}</td>
            <td>{{ substr($r['revision']??$r['registered']??'—',0,12) }}</td>
            <td>{{ Report::PHASES[$r['phase']??'']??'—' }}</td>
            <td>{{ Report::RESULTS[$r['outcome']??'change'] }} @if($r['gap']??0) ・欠落あり @endif</td>
            <td>{{ isset($r['duration'])?number_format($r['duration']/1000,1).'秒':'—' }}</td>
            <td>{{ $r['received']-$r['at'] }} 秒</td></tr>
    @empty<tr><td colspan="8">該当する記録はありません。</td></tr>@endforelse
    </tbody></table></div>
    <div class="api-head"><button class="btn" @disabled(!$offsetPage) wire:click="move(-1)">前へ</button>{{ $offsetPage+1 }} ページ<button class="btn" @disabled(!$history['more']) wire:click="move(1)">次へ</button></div>
</section>
