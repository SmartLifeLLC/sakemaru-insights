<?php

namespace App\Monitoring\Checks\Wms;

use App\Monitoring\Services\SourceReader;

/** 自動発注が有効だった期間 [from, until) と、その期間の曜日別生成時刻。業務DBの時刻は日本時間。 */
final class AutoOrderScheduleHistory
{
    public static function periods(SourceReader $source, string $since): array
    {
        $settings = $source->select('SELECT s.warehouse_id, s.is_auto_order_enabled, s.replenishment_config, s.created_at, s.updated_at,
            w.client_id, c.created_at AS control_created_at
            FROM wms_warehouse_auto_order_settings s
            LEFT JOIN warehouses w ON w.id = s.warehouse_id
            LEFT JOIN wms_auto_order_controls c ON c.client_id = w.client_id');
        $events = [];
        $resets = [];
        // 期間内に設定行が更新された場合だけ履歴を参照。期間より前に最後に保存した設定も必要。
        if (array_filter($settings, fn ($s) => $s->updated_at >= $since)) {
            $rows = $source->select("SELECT client_id, created_at, event, payload FROM wms_auto_order_events
                WHERE line_id IS NULL AND event IN ('WAREHOUSE_SETTINGS_CHANGED', 'RESET_SCOPE_FIXED') ORDER BY created_at, id");
            foreach ($rows as $row) {
                if ($row->event === 'RESET_SCOPE_FIXED') {
                    $resets[$row->client_id] = $row->created_at;

                    continue;
                }
                $data = json_decode((string) $row->payload, true);
                if (isset($data['warehouse_id'], $data['enabled']) && is_array($data['config'] ?? null)) {
                    $events[$data['warehouse_id']][$row->created_at] = [$data['enabled'], $data['config']];
                }
            }
        }

        $periods = [];
        foreach ($settings as $s) {
            $created = (string) $s->created_at;
            $config = json_decode((string) $s->replenishment_config, true);
            $current = [(bool) $s->is_auto_order_enabled, is_array($config) ? $config : []];
            $changes = [];
            if ($s->updated_at >= $since) {
                foreach ($events[$s->warehouse_id] ?? [] as $at => $state) {
                    // 倉庫行と監査イベントの保存が秒をまたぐ場合も、世代と版を含む同じ設定は行の更新時点で有効。
                    if ($at > $s->updated_at && $state == $current) {
                        $at = $s->updated_at;
                    }
                    if ($at >= $created && $at <= $s->updated_at) {
                        $changes[$at] = $state;
                    }
                }
            }
            if ($changes) {
                // 履歴導入前から存在し、初期化でOFFにした記録も無い倉庫は、既存の生成枠を保守的に監視。
                $reset = $resets[$s->client_id] ?? null;
                $legacy = $s->control_created_at !== null && $created < $s->control_created_at;
                $first = reset($changes);
                $changes += [$created => [$legacy && $reset === null, $first[1]]];
                if ($reset !== null && $reset >= $created && $reset <= $s->updated_at) {
                    $changes += [$reset => [false, []]];
                }
                $changes[$s->updated_at] = $current;
                ksort($changes);
            } else {
                // 設定保存履歴のない従来行では、更新日時だけから新規有効化とは判定できない。
                $changes[$created] = $current;
            }
            $times = array_keys($changes);
            foreach ($times as $i => $from) {
                [$enabled, $cfg] = $changes[$from];
                $until = $times[$i + 1] ?? null;
                if ($enabled && ($until === null || $until > $since)) {
                    $periods[] = ['warehouse' => (int) $s->warehouse_id, 'from' => $from, 'until' => $until,
                        'times' => self::timesByWeekday($cfg)];
                }
            }
        }

        return $periods;
    }

    private static function timesByWeekday(array $config): array
    {
        $times = [];
        foreach ((array) ($config['weekdays'] ?? []) as $day) {
            $day = (int) $day;
            $time = $day === 0 ? ($config['sunday_execution_time'] ?? $config['execution_time'] ?? null) : ($config['execution_time'] ?? null);
            if ($day >= 0 && $day <= 6 && is_string($time) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)) {
                $times[$day] = $time;
            }
        }

        return $times;
    }
}
