@use('App\Monitoring\Support\Icon')
@php($rows = $this->rows())
<div>
<x-monitor.shell :page="$this">
    @if ($prices = $this->pricePublication())
        <section class="panel" wire:poll.30s.visible>
            <h2>千里眼の標準価格索引</h2>
            <p>{{ config('monitoring.deployment.client_name') }}（会社ID {{ $prices['tenant'] }}） ·
                {{ !$prices['configured'] ? 'Webの配置設定を確認してください' : (!$prices['enabled'] ? '停止中' : ($prices['eligible'] ? '自動発行が有効' : '再有効化が必要')) }}
            </p>
            @if ($prices['enabled'])
                <table><thead><tr><th>対象Web</th><th>発行状態</th><th>業務日</th><th>商品数</th><th>最終確認</th></tr></thead>
                <tbody>
                @foreach ($prices['nodes'] as $node)
                    @php($receipt = $prices['receipts'][$node] ?? [])
                    <tr><td>{{ $node }}</td><td>{{ match($receipt['status'] ?? '') {
                        'serving' => ($receipt['until'] ?? 0) > time() ? '公開中' : '公開期限切れ',
                        'ready' => ($receipt['repair_limit'] ?? false) ? '内容不一致・要確認' : '発行済・全Webの一致待ち', 'audit' => 'キーの権限監査で停止',
                        'credentials' => 'キー生成・エンジンを確認', 'publication' => '索引発行を再試行中',
                        'configuration', 'worker' => 'Webの実行設定を確認', default => 'Webの応答待ち' } }}</td>
                        <td>{{ $receipt['meta']['date'] ?? '—' }}</td><td>{{ isset($receipt['meta']['count']) ? number_format($receipt['meta']['count']) : '—' }}</td><td>{{ isset($receipt['at']) ? $this->jst($receipt['at']) : '—' }}</td></tr>
                @endforeach
                </tbody></table>
            @endif
            @if ($prices['manage'])
                @if (!$prices['eligible'] && $prices['configured'])
                    <button type="button" class="btn" wire:click="setPricePublication(true)" wire:loading.attr="disabled">標準価格の自動発行を有効にする</button>
                @endif
                @if ($prices['enabled'])
                    <button type="button" class="btn" wire:click="setPricePublication(false)" wire:confirm="標準価格の公開を停止しますか？ 各Webへの反映は最長10分です。" wire:loading.attr="disabled">公開を停止</button>
                @endif
            @endif
        </section>
    @endif
    @if (! $rows)
        <section class="panel"><div class="empty">
            資源収集ノードはまだ登録されていません。<br>
            各サーバーの .env に <span class="mono">MONITOR_NODE_CODE</span>・<span class="mono">MONITOR_NODE_ROLE</span>・<span class="mono">MONITOR_NODE_DISPLAY_NAME</span> を設定し、
            <span class="mono">sakemaru-monitor-resources@.service</span> を起動すると、最初の送信で自動登録されます。
        </div></section>
    @else
        <x-monitor.node-panels :rows="$rows" :range="$this->range" setter="setRange" />
    @endif
</x-monitor.shell>
</div>
