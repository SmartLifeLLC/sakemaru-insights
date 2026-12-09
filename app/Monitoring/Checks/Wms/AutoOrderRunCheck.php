<?php

namespace App\Monitoring\Checks\Wms;

use App\Monitoring\Checks\BusinessCheck;
use App\Monitoring\Contracts\CheckDefinition;
use App\Monitoring\Services\CheckContext;
use App\Monitoring\Services\CheckResult;
use App\Monitoring\Services\Observation;
use App\Monitoring\Services\SourceReader;

/**
 * wms.auto_order_run: 自動発注の定時実行（wms_auto_order_runs, slot_key = "YYYY-MM-DD:HH:MM"）。
 * 有効倉庫があるのに slot 時刻＋猶予までに COMPLETED / NO_OP が無い → ERROR。failed_count>0・一部倉庫未完了 → WARNING。preview は除外。
 */
class AutoOrderRunCheck extends BusinessCheck
{
    public function definition(): CheckDefinition
    {
        return new CheckDefinition('wms.auto_order_run', 'WMS', '自動発注の定時実行', '有効倉庫の自動発注が予定時刻＋猶予までに完了しているか', 1, 900, 900, 'RB-11', false, true, 1, true,
            ['slots' => 'auto', 'grace_minutes' => 90], ['slots', 'grace_minutes'], 'slots=auto で倉庫設定（replenishment_config の weekdays / execution_time / sunday_execution_time）から曜日ごとの予定を読む。固定したい場合だけ ["01:00"] や {"sun":["22:00"]} を指定');
    }

    public function evaluate(CheckContext $ctx): CheckResult
    {
        $src = $ctx->source();
        $grace = (int) $ctx->config('grace_minutes', 90);
        $configured = $ctx->config('slots', 'auto');
        $auto = $configured === 'auto' || $configured === null || $configured === [];
        $periods = AutoOrderScheduleHistory::periods($src, $ctx->nowLocal()->subDays(2)->startOfDay()->toDateTimeString());
        if (! $periods) {
            return CheckResult::single(Observation::healthy('自動発注が有効な倉庫はありません（対象なし）。', ['slot' => 'none']));
        }
        $slots = $upcoming = (array) $configured;
        if ($auto) {
            $slots = $upcoming = [];
            foreach ($periods as $period) {
                foreach ($period['times'] as $dow => $time) {
                    $slots[self::DOW[$dow]][] = $time;
                    if ($period['until'] === null) {
                        $upcoming[self::DOW[$dow]][] = $time;
                    }
                }
            }
        }
        if ($slots === []) {
            return CheckResult::single(Observation::healthy('自動発注の予定枠が設定されていません（倉庫設定に実行時刻なし）。', ['slot' => 'none']));
        }
        $obs = [];
        foreach ($this->dueSlots($ctx, $slots, $grace) as $slot) {
            $obs[] = $this->observeSlot($src, $slot, $periods, $auto, $grace);
        }
        if (! $obs) {
            $next = $this->nextSlot($ctx, $upcoming, $grace);
            $obs[] = Observation::notDue('次の判定は '.($next ? $next['date'].' '.$next['time'].'＋'.$grace.'分' : '—').'。', ['slot' => 'next']);
        }

        return new CheckResult($obs);
    }

    private function observeSlot(SourceReader $src, array $slot, array $periods, bool $auto, int $grace): Observation
    {
        $date = $slot['date'];
        $time = $slot['time'];
        $start = $slot['start']->toDateTimeString();
        $lastStart = $slot['start']->addMinutes(15)->toDateTimeString();
        $scheduled = $stillScheduled = [];
        foreach ($periods as $period) {
            $id = $period['warehouse'];
            if ($auto && ($period['times'][$slot['start']->dayOfWeek] ?? null) !== $time) {
                continue;
            }
            if ($period['from'] <= $start && ($period['until'] === null || $start < $period['until'])) {
                $scheduled[$id] = true;
            }
            if ($period['from'] <= $lastStart && ($period['until'] === null || $lastStart < $period['until'])) {
                $stillScheduled[$id] = true;
            }
        }
        $rows = $src->select('SELECT warehouse_id, status, generated_count, failed_count FROM wms_auto_order_runs WHERE slot_key = ? AND is_preview = 0', [$date.':'.$time]);
        $completed = $by = $ran = [];
        $failed = $generated = 0;
        foreach ($rows as $row) {
            $failed += (int) $row->failed_count;
            if (! isset($scheduled[$row->warehouse_id])) {
                continue;
            }
            $ran[$row->warehouse_id] = true;
            $by[$row->status] = ($by[$row->status] ?? 0) + 1;
            if (in_array($row->status, ['COMPLETED', 'NO_OP'], true)) {
                $completed[$row->warehouse_id] = true;
            }
            $generated += (int) $row->generated_count;
        }
        // WMSは予定から15分間起動できる。その間に枠が解除され、実行記録も無い倉庫は対象外。
        $expected = count(array_intersect_key($scheduled, $stillScheduled + $ran));
        $done = count($completed);
        $scope = ['business_date' => $date, 'slot' => $time];
        $metrics = ['enabled_warehouses' => $expected, 'completed_warehouses' => $done, 'generated' => $generated, 'failed' => $failed] + $by;
        if ($expected > 0 && $done === 0) {
            return Observation::violation("自動発注 {$date} {$time} が予定＋{$grace}分までに完了していません（".($by ? json_encode($by, JSON_UNESCAPED_UNICODE) : '実行記録なし').'）。', $scope, $date, $metrics, [], 'AUTO_ORDER_NOT_COMPLETED');
        }
        if ($failed > 0 || $done < $expected) {
            return Observation::warning("自動発注 {$date} {$time} は失敗 {$failed} 件・完了倉庫 {$done}/{$expected}。", $scope, $date, $metrics, [], 'AUTO_ORDER_PARTIAL');
        }
        if ($expected === 0) {
            return Observation::healthy("自動発注 {$date} {$time} の対象倉庫はありません。", $scope, $date, $metrics);
        }

        return Observation::healthy("自動発注 {$date} {$time} は {$done} 倉庫で完了（発注 {$generated} 件）。", $scope, $date, $metrics);
    }
}
