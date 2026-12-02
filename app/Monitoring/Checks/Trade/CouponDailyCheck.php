<?php

namespace App\Monitoring\Checks\Trade;

use App\Monitoring\Contracts\CheckDefinition;
use App\Monitoring\Services\CheckContext;
use App\Monitoring\Services\CheckResult;
use App\Monitoring\Services\Observation;

/**
 * trade.coupon_daily: 元POS（WBRT0088 の明細行）と店舗・企画別クーポン日別統計の照合。
 * 判定開始: 翌 00:50。実使用0件・出力0件は正常。
 *
 * 期待値は乃蓮の集計（AggregateAppCouponUsageDailyStatistics）と同じ条件で作る（MON-000138 の誤検知対応）:
 * - WBRT0088（時間帯別差分）の明細種別 01 だけを読む。WBRT0085（日締め全件）は同じ取引の再掲のため読まない。
 * - 取引ヘッダー（明細種別 00）の f16 = 1 は訓練取引。集計対象外。
 * - 対象は値引額のある企画のクーポン（インストアコード 98 / 99 始まり）。
 * - 取引は 店舗・端末・取引番号 で数える（取引番号は端末ごとの連番）。
 * - 数量・値引額は各明細の絶対値の合計。
 * 華本番の 2026-11-19〜12-02 の全営業日で 4 指標とも保存値と一致することを確認済みのため、既定で 4 指標を比較する。
 * strict_metrics=false にすると取引数だけを比較する（他の指標は証拠に残す）。
 */
class CouponDailyCheck extends TradeCheck
{
    public function definition(): CheckDefinition
    {
        return new CheckDefinition('trade.coupon_daily', 'TRADE', 'クーポン日別統計の照合', '元POSのクーポン使用と店舗・企画別日別統計の一致', 1, 1800, 1800, 'RB-01', true, true, 1, true,
            ['deadline_time' => '00:50', 'strict_metrics' => true], ['deadline_time', 'strict_metrics'],
            '期待値は WBRT0088 の通常取引（訓練取引を除く）から乃蓮の集計と同じ式で作る。既定で 4 指標（利用明細数・数量・取引数・値引額）を比較する。');
    }

    public function evaluate(CheckContext $ctx): CheckResult
    {
        $date = $ctx->targetBusinessDate(1);
        $deadline = $this->deadlineUtc(date('Y-m-d', strtotime($date.' +1 day')), (string) $ctx->config('deadline_time', '00:50'));
        $scope = ['business_date' => $date];
        if ($ctx->nowUtc->lessThan($deadline)) {
            return CheckResult::single(Observation::notDue("対象営業日 {$date} の判定開始（".$deadline->setTimezone('Asia/Tokyo')->format('m/d H:i').'）前です。', $scope, $date));
        }
        $src = $ctx->source();
        $wm = $this->dailyCloseWatermark($ctx, $date);
        if (! $wm['complete']) {
            return CheckResult::single(Observation::unknown("対象営業日 {$date} の daily_close 受信が完了していないため判定できません（".json_encode($wm['by_status'], JSON_UNESCAPED_UNICODE).'）。', $scope, $date, ['receive' => $wm['by_status']], 'SOURCE_INCOMPLETE'));
        }
        // 取引単位で取り出して PHP で店舗・企画へまとめる（店舗コードのゼロ埋め差を正規化してから数えるため）。
        // f16 は JSON の文字列 "1" でも数値 1 でも訓練として扱う（MySQL / MariaDB / SQLite で同じ結果になる書き方）
        $pos = $src->selectDetail(
            "SELECT rr.store_code, rr.terminal_no, rr.transaction_no, cc.instore_code,
                    COUNT(*) AS line_cnt, SUM(ABS(sr.coupon_quantity)) AS qty, SUM(ABS(sr.coupon_discount)) AS idisc
             FROM ret_tm_received_raw_search_rows sr
             JOIN ret_tm_received_raw_rows rr ON rr.id = sr.raw_row_id
             JOIN ret_coupon_campaigns cc ON cc.instore_code = sr.coupon_key
             WHERE sr.row_type = '01' AND sr.business_date = ?
               AND rr.data_category = 'WBRT0088' AND rr.row_type = '01' AND rr.business_date = ?
               AND (sr.coupon_key LIKE '98%' OR sr.coupon_key LIKE '99%') AND cc.discount_amount > 0
               AND NOT EXISTS (
                   SELECT 1 FROM ret_tm_received_raw_rows h
                   WHERE h.tm_received_source_file_id = rr.tm_received_source_file_id AND h.row_type = '00'
                     AND h.business_date = rr.business_date AND h.transaction_no = rr.transaction_no
                     AND h.store_code = rr.store_code AND h.terminal_no = rr.terminal_no
                     AND CAST(JSON_EXTRACT(h.raw_payload_json, '$.f16') AS CHAR) IN ('1', '\"1\"')
               )
             GROUP BY rr.store_code, rr.terminal_no, rr.transaction_no, cc.instore_code",
            [$date, $date],
        );
        $stats = $src->selectDetail(
            'SELECT st.pos_store_code, c.instore_code, c.campaign_number, s.usage_count, s.coupon_quantity, s.transaction_count, s.item_discount_amount
             FROM ret_app_coupon_usage_daily_statistics s
             JOIN ret_stores st ON st.id = s.ret_store_id
             JOIN ret_coupon_campaigns c ON c.id = s.coupon_campaign_id
             WHERE s.business_date = ?',
            [$date],
        );
        $expected = [];
        foreach ($pos as $r) {
            $k = $this->normalizeStoreCode($r->store_code).'|'.$r->instore_code;
            $expected[$k] ??= ['lines' => 0, 'qty' => 0.0, 'disc' => 0, 'txns' => []];
            $expected[$k]['lines'] += (int) $r->line_cnt;
            $expected[$k]['qty'] += (float) $r->qty;
            $expected[$k]['disc'] += (int) $r->idisc;
            $expected[$k]['txns'][trim((string) $r->terminal_no).'|'.trim((string) $r->transaction_no)] = true;
        }
        $actual = [];
        foreach ($stats as $r) {
            $actual[$this->normalizeStoreCode($r->pos_store_code).'|'.$r->instore_code] = $r;
        }
        $strict = (bool) $ctx->config('strict_metrics', true);
        $missing = [];
        $mismatch = [];
        foreach ($expected as $k => $e) {
            $a = $actual[$k] ?? null;
            $txn = count($e['txns']);
            if (! $a) {
                $missing[] = ['key' => $k, 'pos_txn' => $txn];

                continue;
            }
            $pair = ['key' => $k, 'pos_txn' => $txn, 'stat_txn' => (int) $a->transaction_count,
                'pos_lines' => $e['lines'], 'stat_lines' => (int) $a->usage_count,
                'pos_qty' => round($e['qty'], 3), 'stat_qty' => round((float) $a->coupon_quantity, 3),
                'pos_disc' => $e['disc'], 'stat_disc' => abs((int) $a->item_discount_amount)];
            $txnDiff = $pair['pos_txn'] !== $pair['stat_txn'];
            $otherDiff = $pair['pos_lines'] !== $pair['stat_lines'] || abs($pair['pos_qty'] - $pair['stat_qty']) > 0.0005 || $pair['pos_disc'] !== $pair['stat_disc'];
            if ($txnDiff || ($strict && $otherDiff)) {
                $mismatch[] = $pair;
            }
        }
        $metrics = ['expected_groups' => count($expected), 'stored_groups' => count($actual), 'missing' => count($missing), 'mismatch' => count($mismatch)];
        $watermark = 'daily_close:'.$wm['max_id'];
        if (! $missing && ! $mismatch) {
            $msg = count($expected) === 0 ? "対象営業日 {$date} はクーポン使用0件・集計0件（正常）。" : "対象営業日 {$date} のクーポン統計は元POSと一致（".count($expected).'組）。';

            return CheckResult::single(Observation::healthy($msg, $scope, $date, $metrics, $watermark));
        }
        $stores = array_values(array_unique(array_map(fn ($m) => explode('|', $m['key'])[0], array_merge($missing, $mismatch))));
        $summary = sprintf('クーポン日別統計が元POSと不一致: 期待 %d組 / 保存 %d組 / 欠落 %d / 不一致 %d（%d店舗）', count($expected), count($actual), count($missing), count($mismatch), count($stores));

        return CheckResult::single(Observation::violation($summary, $scope, $date, $metrics, ['missing' => array_slice($missing, 0, 20), 'mismatch' => array_slice($mismatch, 0, 20), 'stores' => $stores], 'COUPON_STATS_MISMATCH', \App\Monitoring\Enums\Severity::ERROR, $watermark));
    }
}
