<?php

namespace App\Monitoring\AppApi;

final class Vectors
{
    public static function blank(): array
    {
        return ['gap' => 0, 'frames' => 0, 'full' => 0, 'verified' => 0, 'loss' => 0, 'mismatch' => 0, 'features' => [], 'versions' => [], 'overflow' => 0];
    }

    public static function frame(array $r): array
    {
        $v = self::blank();
        $v['frames'] = 1;
        $v['full'] = (int) $r['full'];
        $v['verified'] = (int) ($r['full'] && $r['check'] === 'match');
        $v['mismatch'] = (int) ($r['check'] === 'mismatch');
        $v['loss'] = $r['loss'];
        foreach ($r['rows'] as [$revision,$feature,$row]) {
            self::add($v['features'], $feature, $row, 1);
            self::add($v['versions'], 'v'.$revision.':'.$feature, $row, 1);
        }

        return $v;
    }

    private static function add(array &$target, string $name, array $counts, int $sign): void
    {
        $target[$name] ??= array_fill(0, 21, 0);
        foreach ($counts as $i => $count) {
            $target[$name][$i] += $sign * $count;
        }
        if (! array_sum($target[$name])) {
            unset($target[$name]);
        }
    }

    public static function merge(array &$target, array $v, int $sign = 1): void
    {
        foreach (['gap', 'frames', 'full', 'verified', 'loss', 'mismatch'] as $key) {
            $target[$key] += $sign * $v[$key];
        }
        foreach ($v['features'] as $feature => $row) {
            self::add($target['features'], $feature, $row, $sign);
        }
        if ($target['overflow'] || $v['overflow']) {
            $target['versions'] = [];
            $target['overflow'] = 1;

            return;
        }
        foreach ($v['versions'] as $name => $row) {
            self::add($target['versions'], $name, $row, $sign);
            if (count($target['versions']) > 128) {
                $target['versions'] = [];
                $target['overflow'] = 1;
                break;
            }
        }
    }

    public static function total(array $row): int
    {
        return array_sum(array_slice($row, 0, 7));
    }

    public static function band(array $row, int $percent): string
    {
        if ($row[0] < 20) {
            return '—';
        }
        $count = 0;
        $bounds = [0, 50, 100, 250, 500, 1000, 2000, 5000, 10000];
        for ($i = 0; $i < 9; $i++) {
            $count += $row[7 + $i];
            if ($count * 100 >= $row[0] * $percent) {
                return $i === 8 ? '10秒超' : ($i === 0 ? '〜50 ms' : $bounds[$i].'超〜'.$bounds[$i + 1].' ms');
            }
        }

        return '—';
    }

    public static function metrics(array $v): array
    {
        $sum = array_fill(0, 21, 0);
        $main = $sync = $all = 0;
        $ranking = $quality = [];
        foreach ($v['features'] as $f => $row) {
            $n = self::total($row);
            $all += $n;
            foreach (array_slice($row, 0, 7) as $i => $c) {
                $sum[$i] += $c;
            }
            if (in_array($f, ['sync', 'menus', 'navigation'], true)) {
                $sync += $n;
            }
            if (! in_array($f, ['catalog', 'quick', 'detail', 'analysis', 'post', 'bookmark', 'ledger', 'export'], true)) {
                continue;
            }
            $main += $n;
            $ranking[$f] = $n;
            $slow = array_sum(array_slice($row, 12, 4));
            $quality[$f] = ['count' => $row[0], 'slow' => $slow,
                'protected' => Report::sparse([$slow, $row[0] - $slow, $row[0], $n - $row[0], $row[5], $n - $row[5], $n - $row[0] - $row[5]]),
                'p50' => self::band($row, 50), 'p95' => self::band($row, 95), 'errors' => $row[5], 'total' => $n];
        }
        arsort($ranking);
        $get = fn ($f) => $v['features'][$f] ?? array_fill(0, 21, 0);
        $catalog = $get('catalog');

        return compact('ranking', 'quality', 'all', 'main', 'sync') + [
            'other' => $all - $sync - $main, 'errors' => $sum[5], 'limited' => $sum[3], 'unauth' => $sum[1], 'denied' => $sum[2],
            'login' => $get('login'), 'refresh' => $get('refresh'), 'analysis' => $get('analysis'),
            'exceeded' => $catalog[16], 'empty' => $catalog[17], 'within' => $catalog[17] + $catalog[18],
            'quick' => $get('quick'), 'verified' => $v['verified'], 'frames' => $v['frames'], 'full' => $v['full'],
            'gap' => $v['gap'], 'loss' => $v['loss'], 'mismatch' => $v['mismatch'], 'overflow' => $v['overflow']];
    }
}
