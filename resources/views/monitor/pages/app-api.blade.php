@use('App\Monitoring\AppApi\Report')
<div>
<x-monitor.shell :page="$this">
    <x-slot:toolbar>
        <nav class="tabs" aria-label="アプリAPI">
            @foreach ($tabs as $key=>$label)
                <button class="{{ $tab===$key?'active':'' }}" wire:click="$set('tab','{{ $key }}')" @if($tab===$key) aria-current="page" @endif>{{ $label }}</button>
            @endforeach
        </nav>
    </x-slot:toolbar>
    <div class="api-view" wire:key="api-{{ $tab }}" @if(!$detail) wire:poll.{{ $tab==='overview'?'60':'300' }}s.visible @endif>
        @if($nodes)
            @include('monitor.api.state')
        @endif
        @if($history)
            @include('monitor.api.history')
        @endif
        @if($stats)
            @include('monitor.api.charts')
        @endif
    </div>
    @if($detail)
        <x-slot:drawer>
            <div class="drawer-backdrop" wire:click="closeDetail"></div>
            <aside class="drawer api-view" role="dialog" aria-modal="true" aria-label="復元詳細" x-data x-trap="true" x-on:keydown.escape.window="$wire.closeDetail()">
                <div class="drawer-top"><h2>{{ $detail['node'] }}　復元記録</h2><button class="btn" wire:click="closeDetail">閉じる</button></div>
                <div class="api-pad">
                    <p>選択記録の受信　{{ Report::time($detail['received']) }} JST</p>
                    @foreach($detail['records'] as $e)
                        <article class="api-step">
                            <small>{{ Report::time($e['at']) }}　{{ Report::MODES[$e['mode']??'']??'定期観測' }}</small>
                            <h3>{{ Report::PHASES[$e['phase']??'']??'状態変化' }}　{{ Report::RESULTS[$e['outcome']??'change'] }}</h3>
                            @if(isset($e['duration']))<p>開始から {{ number_format($e['duration']/1000,2) }} 秒</p>@endif
                            @foreach(['revision'=>'対象版','manifest'=>'台帳','running'=>'稼働版','registered'=>'登録版','approved'=>'登録台帳'] as $field=>$label)
                                @if(isset($e[$field]))<small>{{ $label }}</small><code>{{ $e[$field] }}</code>@endif
                            @endforeach
                            @foreach(['previous'=>'永続記録の切替前','attempted'=>'試行先'] as $field=>$label)
                                @if(isset($e[$field]))<small>{{ $label }}</small><code>{{ $e[$field][0] }}</code>@endif
                            @endforeach
                            @if(($e['gap']??0)>0)<p class="api-warn">直前に未送達 {{ $e['gap'] }} 件</p>@endif
                        </article>
                    @endforeach
                    <p>閉鎖を確認できない場合は次の反映を保留し、現地で公開許可とサービス状態を確認してください。</p>
                </div>
            </aside>
        </x-slot:drawer>
    @endif
</x-monitor.shell>
@script
<script>
    // Erase the previous Livewire render on access loss, including an open detail drawer.
    $wire.$hook('commit', ({ fail }) => {
        fail(() => {
            $wire.$el.querySelectorAll('.api-view').forEach(view => view.replaceChildren());
        });
    });
</script>
@endscript
</div>
