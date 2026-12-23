<?php

namespace App\Monitoring\AppApi;

use App\Monitoring\Services\StatsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class Report
{
    public const NAMES = ['catalog' => '商品検索の1ページ目', 'quick' => '簡易検索の1ページ目', 'analysis' => '分析の1ページ目', 'detail' => '商品詳細', 'post' => 'チャット投稿', 'bookmark' => 'ブックマーク変更', 'ledger' => '台帳表示', 'export' => '出力要求'];

    public const MODES = ['boot' => '起動時復元', 'publish' => '手動反映', 'rollback' => '切り戻し', 'disarm' => '登録解除', 'check' => '事前確認', 'cleanup' => '終了処理'];

    public const RESULTS = ['verified' => '最終検査通過', 'failed' => '失敗', 'armed' => '登録済み', 'unchanged' => '同版再登録', 'checked' => '確認のみ', 'disarmed' => '解除済み', 'skipped' => '対象外', 'change' => '現況変化', 'unit_failed' => '異常終了', 'unit_ok' => '処理終了', 'unit_final' => 'サービス終了確認', 'step' => '進行記録'];

    public const PHASES = ['start' => '開始', 'registration' => '登録', 'guard' => '監査・Web待機', 'verify' => '版・台帳検査', 'mount' => 'マウント', 'database' => 'DB検査', 'open' => '公開前検査', 'postcheck' => '公開後検査', 'verified' => '公開検証完了', 'cleanup' => '終了確認'];

    public static function time(?int $at): string
    {
        return $at ? CarbonImmutable::createFromTimestamp($at, 'Asia/Tokyo')->format('m/d H:i:s') : '—';
    }

    public static function count(?int $n, bool $verified = true): string
    {
        return $n === null || (! $verified && $n === 0) ? '—' : ($n > 0 && $n < 5 ? '少数' : number_format($n));
    }

    public static function sparse(array $counts): bool
    {
        foreach ($counts as $n) {
            if ($n > 0 && $n < 5) {
                return true;
            }
        }

        return false;
    }

    public static function ratio(int $n, int $d, int $digits = 1): string
    {
        if ($d < 20 || ($n > 0 && $n < 5) || ($d > $n && $d - $n < 5)) {
            return '—';
        }

        return number_format($n * 100 / $d, $digits).'%';
    }

    public static function invalidate(): void
    {
        $sources = Access::bindings('usage');
        $now = CarbonImmutable::now('Asia/Tokyo');
        $to = $now->startOfDay();
        Cache::forget('monitor-api-detail:'.hash('sha256', json_encode([$sources, $to->timestamp])));
        Cache::forget(self::cacheKey($sources, 86400, $to->subDays(7), $to));
        foreach (array_keys(StatsService::PERIODS) as $period) {
            [$start,$end] = StatsService::window($period, $now);
            Cache::forget(self::cacheKey($sources, 3600, $start, $end));
        }
    }

    private static function cacheKey(array $sources, int $step, CarbonImmutable $from, CarbonImmutable $to): string
    {
        return 'monitor-api-v1:'.hash('sha256', json_encode([$sources, $step, $from->timestamp, $to->timestamp]));
    }

    public static function breakdown(): array
    {
        $sources = Access::sources('usage');
        $to = CarbonImmutable::now('Asia/Tokyo')->startOfDay()->timestamp;
        $key = 'monitor-api-detail:'.hash('sha256', json_encode([$sources, $to]));

        return Cache::remember($key, 300, static function () use ($sources, $to) {
            $hosts = array_fill_keys(array_keys($sources), Vectors::blank());
            $hours = array_fill(0, 24, Vectors::blank());
            $rows = DB::connection('monitor_store')->table('monitor_api_windows')->whereIn('source', $sources)
                ->where('seconds', 3600)->whereBetween('at', [$to - 604800, $to - 1])->cursor();
            foreach ($rows as $row) {
                $v = json_decode($row->payload, true, 9, JSON_THROW_ON_ERROR);
                Vectors::merge($hosts[array_search($row->source, $sources, true)], $v);
                Vectors::merge($hours[(int) gmdate('G', $row->at + 32400)], $v);
            }

            return ['hosts' => array_map(Vectors::metrics(...), $hosts), 'hours' => array_map(Vectors::metrics(...), $hours)];
        });
    }

    public static function changes(): array
    {
        $sources = Access::sources('recovery');
        $to = CarbonImmutable::now('Asia/Tokyo')->startOfDay()->timestamp;

        return self::events()->whereIn('source', $sources)->whereBetween('at', [$to - 604800, $to - 1])
            ->whereIn('outcome', ['verified', 'armed', 'unchanged', 'failed'])->orderByDesc('at')->limit(12)->get()
            ->map(fn ($row) => ['node' => array_search($row->source, $sources, true)] + json_decode($row->payload, true))->all();
    }

    public static function timeSeries(?string $period = null): array
    {
        $sources = Access::sources('usage');
        $now = CarbonImmutable::now('Asia/Tokyo');
        $step = $period ? 3600 : 86400;
        if ($period) {
            [$from,$to] = StatsService::window($period, $now);
        } else {
            $to = $now->startOfDay();
            $from = $to->subDays(7);
        }
        $cacheKey = self::cacheKey($sources, $step, $from, $to);

        return Cache::remember($cacheKey, 300, static function () use ($sources, $step, $from, $to, $period, $now) {
            $byDate = [];
            $sum = $prev = Vectors::blank();
            $start = $period ? $from->timestamp : $from->timestamp - 7 * 86400;
            // For long moving periods read full JST days plus the partial hours at each edge.
            $firstDay = intdiv($start + 32400 + 86399, 86400) * 86400 - 32400;
            $lastDay = intdiv($to->timestamp + 32400, 86400) * 86400 - 32400;
            $query = DB::connection('monitor_store')->table('monitor_api_windows')->whereIn('source', $sources);
            if ($period && $firstDay < $lastDay) {
                $query->where(function ($q) use ($start, $firstDay, $lastDay, $to) {
                    foreach ([[3600, $start, $firstDay], [86400, $firstDay, $lastDay], [3600, $lastDay, $to->timestamp]] as [$grain,$lower,$upper]) {
                        if ($lower < $upper) {
                            $q->orWhere(fn ($part) => $part->where('seconds', $grain)->whereBetween('at', [$lower, $upper - 1]));
                        }
                    }
                });
            } else {
                $query->where('seconds', $step)->where('at', '>=', $start)->where('at', '<', $to->timestamp);
            }
            $rows = $query->select('at', 'payload')->orderBy('at')->cursor();
            foreach ($rows as $row) {
                $v = json_decode($row->payload, true, 9, JSON_THROW_ON_ERROR);
                if ($row->at < $from->timestamp) {
                    Vectors::merge($prev, $v);

                    continue;
                }
                Vectors::merge($sum, $v);
                $day = CarbonImmutable::createFromTimestamp($row->at, 'Asia/Tokyo')->format('m/d');
                $byDate[$day] ??= Vectors::blank();
                Vectors::merge($byDate[$day], $v);
            }
            $days = [];
            for ($day = $from->setTimezone('Asia/Tokyo')->startOfDay(); $day < $to; $day = $day->addDay()) {
                $key = $day->format('m/d');
                $days[$key] = Vectors::metrics($byDate[$key] ?? Vectors::blank());
            }
            $expected = 2 * intdiv(min($to->timestamp, $now->timestamp) - $from->timestamp, 300);
            $certain = $expected > 0 && $sum['verified'] === $expected && $sum['frames'] === $expected;
            $comparable = $certain && ! $period && ! $sum['overflow'] && ! $prev['overflow']
                && $prev['verified'] === $expected && $prev['frames'] === $expected;

            return ['days' => $days, 'metrics' => Vectors::metrics($sum), 'previous' => Vectors::metrics($prev),
                'expected' => $expected, 'certain' => $certain, 'comparable' => $comparable, 'from' => $from->timestamp, 'to' => $to->timestamp];
        });
    }

    private static function events()
    {
        return DB::connection('monitor_store')->table('monitor_api_events');
    }

    public static function nodes(bool $summary = false): array
    {
        $sources = Access::sources('recovery');
        $rows = DB::connection('monitor_store')->table('monitor_api_nodes')->whereIn('source', $sources)->get()->keyBy('source');
        $nodes = [];
        foreach ($sources as $alias => $source) {
            $row = $rows->get($source);
            $s = json_decode($row->snapshot ?? '{}', true, 9, JSON_THROW_ON_ERROR);
            if (($row->epoch ?? null) !== config('app_api_monitor.nodes.'.$alias.'.epoch')) {
                $s = [];
            }
            $fresh = $s && now()->timestamp - $s['at'] <= 180 && now()->timestamp >= $s['at'];
            $registered = $s['registered'] ?? null;
            $match = isset($s['manifest'],$s['approved']) && $s['manifest'] === $s['approved'] && $s['running'] === $registered;
            $result = '未照合';
            $eventId = null;
            $last = null;
            if ($s && ! $summary) {
                $events = self::events()->where('source', $source)->where('epoch', $row->epoch)->where('boot', $s['boot']);
                $boot = (clone $events)->where('mode', 'boot')->orderByDesc('seq')->first();
                if ($boot) {
                    $proof = $events->where('attempt', $boot->attempt)->orderByDesc('seq')->limit(40)->get();
                    $record = json_decode($boot->payload, true);
                    $result = self::verdict($proof, $record);
                    $eventId = $boot->id;
                } elseif ($s['same'] ?? false) {
                    $result = '登録時と同じ起動';
                } elseif ($registered) {
                    $result = $s['uptime'] > 900 ? '結果未着' : '起動待機';
                } elseif ($s['registration'] === 'absent') {
                    $result = '登録なし';
                }
                $verified = self::events()->where('source', $source)->where('outcome', 'verified')->orderByDesc('at')->limit(20)->get();
                if ($verified->isNotEmpty()) {
                    $proofs = self::events()->where('source', $source)->whereIn('attempt', $verified->pluck('attempt'))->get()->groupBy('attempt');
                    foreach ($verified as $event) {
                        $record = json_decode($event->payload, true);
                        if (self::verdict($proofs[$event->attempt]->whereStrict('epoch', $event->epoch)->whereStrict('boot', $event->boot), $record) === '復元成功') {
                            $last ??= $record;
                            if ($record['revision'] === $s['running'] && $record['manifest'] === $s['manifest']) {
                                $last['current'] = true;
                                break;
                            }
                        }
                    }
                }
            }
            $nodes[$alias] = compact('s', 'fresh', 'match', 'result', 'eventId', 'last') + ['received' => $row->received ?? null];
        }

        return $nodes;
    }

    public static function verdict($proof, array $record): string
    {
        $proof = $proof->filter(fn ($e) => $e->attempt === $record['attempt'] && $e->boot === $record['boot']);
        if ($proof->contains('outcome', 'failed') || $proof->contains('outcome', 'unit_failed')) {
            return '復元失敗';
        }
        if ($record['outcome'] === 'skipped') {
            return '対象外';
        }
        if ($record['outcome'] !== 'verified') {
            return now()->timestamp - $record['at'] > 900 ? '結果未着' : '試行中';
        }
        $guard = $proof->first(fn ($e) => json_decode($e->payload, true)['phase'] === 'guard');
        $target = json_decode($guard->payload ?? '{}', true);

        return $record['mode'] === 'boot' && $record['phase'] === 'verified' && $record['revision'] !== null
            && ($target['mode'] ?? null) === 'boot' && $target['outcome'] === 'step' && $target['seq'] < $record['seq']
            && ($target['revision'] ?? null) === $record['revision'] && ($target['manifest'] ?? null) === $record['manifest']
            && $proof->where('seq', '>', $record['seq'])->contains('outcome', 'unit_ok')
            && $proof->where('seq', '>', ($proof->firstWhere('outcome', 'unit_ok')->seq ?? PHP_INT_MAX))->contains('outcome', 'unit_final') ? '復元成功' : '実行結果未確認';
    }

    /** Base the denominator on observed, eligible boots only. Never infer a boot from silence. */
    public static function recoveryStats(): ?array
    {
        $sources = Access::sources('recovery');

        return Cache::remember('monitor-api-boots:'.hash('sha256', json_encode($sources)), 300, static function () use ($sources) {
            $now = now()->timestamp;
            $records = self::events()->whereIn('source', $sources)->whereBetween('at', [$now - 30 * 86400, $now])
                ->where(fn ($q) => $q->whereIn('mode', ['boot', 'cleanup'])->orWhereNull('mode'))
                ->orderByDesc('at')->limit(2001)->get();
            if ($records->count() > 2000) {
                return null;
            }
            $total = $known = $success = $unknown = 0;
            $boots = $records->groupBy(fn ($e) => $e->source.'-'.$e->boot);
            foreach ($boots as $events) {
                $eligible = false;
                $since = $now;
                $attempts = [];
                foreach ($events as $e) {
                    $r = json_decode($e->payload, true, 9, JSON_THROW_ON_ERROR);
                    $since = min($since, $e->at - ($r['uptime'] ?? 0));
                    if ($e->mode === 'boot') {
                        if ($r['phase'] === 'guard' && $r['revision']) {
                            $eligible = true;
                        }
                        $attempts[$e->attempt] = true;
                    } elseif (($r['registration'] ?? null) === 'valid' && ! $r['same']) {
                        $eligible = true;
                    }
                }
                if (! $eligible) {
                    if ($attempts && ! $events->contains('outcome', 'skipped')) {
                        $unknown++;
                    }

                    continue;
                }
                if ($now - $since < 900 || $now - $since > 30 * 86400) {
                    continue;
                }
                $total++;
                if (count($attempts) !== 1) {
                    continue;
                }
                $boot = $events->where('mode', 'boot')->sortByDesc('seq')->first();
                $proof = $events->whereStrict('epoch', $boot->epoch);
                $result = self::verdict($proof, json_decode($boot->payload, true));
                if ($result === '復元成功') {
                    $success++;
                }
                if (in_array($result, ['復元成功', '復元失敗'], true)) {
                    $known++;
                }
            }

            return compact('total', 'known', 'success', 'unknown');
        });
    }

    public static function history(string $alias, string $result, int $page): array
    {
        $sources = Access::sources('recovery');
        $q = self::events()->whereIn('source', $sources);
        if ($alias !== '') {
            $q->where('source', $sources[$alias] ?? 'none');
        }
        if ($result !== '') {
            $q->where('outcome', $result);
        } else {
            $q->whereNotIn('outcome', ['unit_ok', 'unit_final']);
        }
        $list = $q->orderByDesc('at')->orderByDesc('seq')->offset(max(0, min(500, $page)) * 20)->limit(21)->get();
        $more = $list->count() > 20;
        $records = $list->take(20)->map(fn ($e) => ['id' => $e->id, 'node' => array_search($e->source, $sources, true),
            'received' => $e->received] + json_decode($e->payload, true, 9, JSON_THROW_ON_ERROR));

        return compact('records', 'more');
    }

    public static function detail(int $id): array
    {
        $sources = Access::sources('recovery');
        $e = self::events()->whereIn('source',$sources)->find($id);
        abort_unless($e,404);
        $rows = $e->attempt ? self::events()->where(['source' => $e->source, 'epoch' => $e->epoch, 'attempt' => $e->attempt, 'boot' => $e->boot])
            ->orderBy('seq')->limit(40)->get() : collect([$e]);

        return ['node' => array_search($e->source,$sources,true), 'received' => $e->received,
            'records' => $rows->map(fn ($r) => json_decode($r->payload,true,9,JSON_THROW_ON_ERROR))->all()];
    }
}
