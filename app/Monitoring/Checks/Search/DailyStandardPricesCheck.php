<?php

namespace App\Monitoring\Checks\Search;

use App\Monitoring\Checks\AbstractCheck;
use App\Monitoring\Contracts\CheckDefinition;
use App\Monitoring\Services\CheckContext;
use App\Monitoring\Services\CheckResult;
use App\Monitoring\Services\Observation;

final class DailyStandardPricesCheck extends AbstractCheck
{
    public function definition(): CheckDefinition
    {
        return new CheckDefinition('search.daily_standard_prices', 'SEARCH', '標準価格の日次更新',
            '各Webの更新結果と04:30までの成功を確認', 1, 300, 300, 'RB-16', false, false, 1);
    }

    public function evaluate(CheckContext $ctx): CheckResult
    {
        $tenant = (int) config('price_publication.tenant');
        $nodes = config('price_publication.nodes', []);
        if ($tenant <= 0) {
            return CheckResult::single(Observation::notDue('この会社は標準価格の日次更新の監視対象外です。'));
        }
        if (!$nodes) {
            return CheckResult::single(Observation::violation('標準価格を監視するWebが未設定です。', ['tenant' => $tenant]));
        }

        $now = $ctx->nowLocal();
        $start = $now->startOfDay();
        // Before today's deadline the previous successful day still covers the node.
        $due = $now->lt($start->setTime(4, 30)) ? $start->subDay() : $start;
        $observations = [];
        $versions = [];
        foreach ($nodes as $node) {
            $scope = ['tenant' => $tenant, 'node' => $node];
            $row = $ctx->source()->select('SELECT status, generation, last_success_at, last_checked_item_count, last_error FROM srh_search_sync_states WHERE name = ?',
                ['standard_prices_'.$tenant.'_'.sha1($node)])[0] ?? null;
            if (($row->status ?? '') === 'success' && $row->last_success_at >= $start->toDateTimeString()
                && $row->last_success_at <= $now->toDateTimeString() && $row->generation) {
                $versions[$node] = $row->generation;
            }
            if (($row->status ?? '') === 'failed') {
                $reason = match ($row->last_error) {
                    'credentials', 'audit' => 'キー・閲覧権限の確認',
                    'publication' => '価格索引の作成・検証',
                    default => '実行設定',
                };
                $observations[] = Observation::violation("{$node} の標準価格更新に失敗しました（{$reason}）。", $scope, errorCode: 'PRICE_SYNC_FAILED');
            } elseif (!$row || !$row->generation || !$row->last_success_at || $row->last_success_at < $due->toDateTimeString()
                || $row->last_success_at > $now->toDateTimeString()) {
                $observations[] = Observation::violation("{$node} の標準価格更新の成功記録がありません。cronの未実行・更新または記録の失敗を確認してください。",
                    $scope, errorCode: 'PRICE_SYNC_MISSING');
            } else {
                $observations[] = Observation::healthy("{$node} の標準価格は {$row->last_success_at} に更新確認済みです。", $scope,
                    metrics: ['items' => (int) $row->last_checked_item_count]);
            }
        }

        if ($now->gte($start->setTime(4, 30)) && count($versions) === count($nodes)) {
            $scope = ['tenant' => $tenant, 'comparison' => 'price_versions'];
            $observations[] = count(array_unique($versions)) === 1
                ? Observation::healthy('全Webの日次標準価格が一致しています。', $scope)
                : Observation::violation('Web間で標準価格の業務日または内容が異なります。当日中に両Webの価格を再確認してください。',
                    $scope, errorCode: 'PRICE_VERSION_MISMATCH');
        }

        return new CheckResult($observations);
    }
}
