<?php

namespace App\Monitoring\Checks\Core;

use App\Monitoring\Checks\BusinessCheck;
use App\Monitoring\Contracts\CheckDefinition;
use App\Monitoring\Services\CheckContext;
use App\Monitoring\Services\CheckResult;
use App\Monitoring\Services\Observation;

/**
 * core.external_collaboration: 外部連携取込（external_collaboration_data）。種類（edi_type）×連携先ごとの最新状態で判定。
 * VALIDATION_ERROR → ERROR。APPLY_ERROR は失敗行数や経過時間にかかわらず通知対象外。APPLY_WAIT・VALIDATING 等が 2 時間超 → WARNING。成功でも failed_count>0 → WARNING。
 * 共通仕様の売上Web取込で受注バラ数量列の欠落が単発なら、同じ連携の直前の監視対象を判定する。
 * 飛脚（MOBILE_COLLECT）分は飛脚側の delivery.external_sync で扱うため除外する。
 */
class ExternalCollaborationCheck extends BusinessCheck
{
    public const KEY = 'core.external_collaboration';
    public const VALIDATION_ERROR = 'EXTERNAL_VALIDATION_ERROR';

    // Core は例外のメッセージとスタックを CR 2 個で区切って保存する。
    private const MISSING_ORDER_PIECES = 'Undefined array key "受注バラ数量"'."\r\r";

    public function definition(): CheckDefinition
    {
        return new CheckDefinition(self::KEY, 'CORE', '外部連携取込', '外部連携データ（売上・入金・仕入・支払等）の取込失敗（APPLY_ERROR を除く）', 2, 600, 600, 'RB-18', false, false, 1, true,
            ['lookback_hours' => 24, 'wait_minutes' => 120, 'exclude_partners' => ['MOBILE_COLLECT']], ['lookback_hours', 'wait_minutes', 'exclude_partners']);
    }

    public function evaluate(CheckContext $ctx): CheckResult
    {
        $since = $this->jst($ctx->nowUtc->subHours((int) $ctx->config('lookback_hours', 24)));
        $exclude = array_values(array_filter((array) $ctx->config('exclude_partners', [])));
        $placeholders = $exclude ? implode(',', array_fill(0, count($exclude), '?')) : "''";
        $rows = $ctx->source()->select("SELECT d.id, d.edi_type, d.external_collaboration_partner AS partner, d.status, d.total_lines, d.success_count, d.failed_count, d.created_at, SUBSTR(d.debug_message, 1, 300) AS msg
            FROM external_collaboration_data d
            JOIN (
                SELECT CASE WHEN SUM(missing_column) = 1 THEN MAX(CASE WHEN missing_column = 0 THEN id END)
                            ELSE MAX(id) END AS max_id
                FROM (
                    SELECT id, edi_type, external_collaboration_partner,
                           CASE WHEN edi_type = 'EARNING' AND external_collaboration_partner = 'COMMON_SPECIFICATION'
                                  AND data_method = 'WEB' AND status = 'VALIDATION_ERROR'
                                  AND total_lines = 0 AND success_count = 0 AND failed_count = 0
                                  AND HEX(SUBSTR(debug_message, 1, ?)) = ?
                                THEN 1 ELSE 0 END AS missing_column
                    FROM external_collaboration_data
                    WHERE created_at >= ? AND COALESCE(external_collaboration_partner, '') NOT IN ({$placeholders})
                ) candidates
                GROUP BY edi_type, external_collaboration_partner
            ) m ON m.max_id = d.id",
            [mb_strlen(self::MISSING_ORDER_PIECES, 'UTF-8'), strtoupper(bin2hex(self::MISSING_ORDER_PIECES)), $since, ...$exclude]);
        $now = $ctx->nowLocal();
        $obs = [];
        foreach ($rows as $r) {
            $kind = $r->edi_type.'/'.($r->partner ?: '-');
            $scope = ['collaboration' => $kind];
            $ev = ['data_id' => (int) $r->id, 'status' => $r->status, 'message' => $r->msg];
            $metrics = ['total_lines' => (int) $r->total_lines, 'success' => (int) $r->success_count, 'failed' => (int) $r->failed_count];
            if ($r->status === 'APPLY_ERROR') {
                // 最新行の選択後に除外する。過去のエラーを再検知せず、同じ連携の継続通知を止める。
                $obs[] = Observation::healthy("外部連携 {$kind} の最新は APPLY_ERROR のため通知対象外です（#{$r->id}）。", $scope, null, $metrics);
            } elseif ($r->status === 'VALIDATION_ERROR') {
                $obs[] = Observation::violation("外部連携 {$kind} の取込が {$r->status} です（#{$r->id}）。", $scope, null, $metrics, $ev, self::VALIDATION_ERROR);
            } elseif ($r->status !== 'APPLYING_SUCCESS' && \Carbon\CarbonImmutable::parse($r->created_at, 'Asia/Tokyo')->diffInMinutes($now) > (int) $ctx->config('wait_minutes', 120)) {
                $obs[] = Observation::warning("外部連携 {$kind} が {$r->status} のまま止まっています（#{$r->id}）。", $scope, null, $metrics, $ev, 'EXTERNAL_STALLED');
            } elseif ((int) $r->failed_count > 0) {
                $obs[] = Observation::warning("外部連携 {$kind} は取込済みだが、失敗行 {$r->failed_count}/{$r->total_lines}。", ['collaboration' => $kind, 'state' => 'failed_lines'], null, $metrics, $ev, 'EXTERNAL_FAILED_LINES');
                $obs[] = Observation::healthy("外部連携 {$kind} の最新は取込済み。", $scope, null, $metrics);
            } else {
                $obs[] = Observation::healthy("外部連携 {$kind} の最新は取込済み。", $scope, null, $metrics);
            }
        }

        return new CheckResult($obs ?: [Observation::healthy('直近に監視対象となる外部連携取込はありません。', ['collaboration' => 'none'])]);
    }
}
