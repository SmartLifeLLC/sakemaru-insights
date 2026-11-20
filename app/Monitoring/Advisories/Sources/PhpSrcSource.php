<?php

namespace App\Monitoring\Advisories\Sources;

use App\Monitoring\Advisories\AdvisoryRecord;
use App\Monitoring\Advisories\Environment;
use App\Monitoring\Advisories\VersionRange;
use Carbon\CarbonImmutable;

/**
 * PHP 本体（php/php-src）のリポジトリ セキュリティアドバイザリ。
 * PHP 本体は Composer パッケージではないため GitHub Advisory Database（composer）には載らず、NVD の CPE 付与は公開から数日以上遅れる。
 * 公開当日に拾える一次情報源はここだけ。期間内に更新された公開済みアドバイザリを取り、影響範囲（">= 8.3.0, < 8.3.37" 形式）を導入 PHP と照合する。
 */
class PhpSrcSource extends BaseSource
{
    public function key(): string
    {
        return 'phpsrc';
    }

    public function fetch(CarbonImmutable $since, CarbonImmutable $now, Environment $env): array
    {
        $token = $this->secret('github_token_env');
        $php = $env->phpVersion();
        $out = [];
        $url = $this->endpoint();
        $query = ['state' => 'published', 'sort' => 'updated', 'direction' => 'desc', 'per_page' => 100];
        for ($page = 0; $page < 5 && $url; $page++) {
            $req = $this->http()->withHeaders(['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28']);
            if ($token !== null) {
                $req = $req->withToken($token);
            }
            $r = $this->get($req, $url, $page === 0 ? $query : [], 'php-src Advisory');
            $older = false;
            foreach ((array) $r->json() as $a) {
                if (! is_array($a) || empty($a['ghsa_id']) || ! empty($a['withdrawn_at'])) {
                    continue;
                }
                $updatedAt = isset($a['updated_at']) ? CarbonImmutable::parse($a['updated_at'], 'UTC') : null;
                if ($updatedAt && $updatedAt->lt($since)) {
                    $older = true; // 更新日の降順なので、以降のページは不要

                    continue;
                }
                [$affected, $installedAffected] = $this->affected((array) ($a['vulnerabilities'] ?? []), $php);
                $score = $this->score($a);
                $out[] = new AdvisoryRecord(
                    'phpsrc', (string) $a['ghsa_id'], $a['cve_id'] ?? null, (string) ($a['summary'] ?? $a['ghsa_id']), $a['description'] ?? null,
                    AdvisoryRecord::normalizeSeverity($a['severity'] ?? null, $score), $score, $a['html_url'] ?? null,
                    ['php'], $affected,
                    isset($a['published_at']) ? CarbonImmutable::parse($a['published_at'], 'UTC') : null,
                    $updatedAt, false, $installedAffected,
                );
            }
            $url = $older ? null : $this->nextLink((string) $r->header('Link'));
        }

        return $out;
    }

    /**
     * @param  array<int,mixed>  $vulns
     * @return array{0:array<int,array<string,mixed>>,1:bool}
     */
    private function affected(array $vulns, string $php): array
    {
        $rows = [];
        $any = false;
        $lowest = null; // 範囲の下限のうち最も古い系列（これより古い導入版はサポート終了系列）
        foreach ($vulns as $v) {
            $range = trim((string) ($v['vulnerable_version_range'] ?? ''));
            $hit = $range !== '' ? VersionRange::contains($range, $php) : null;
            $any = $any || $hit === true;
            if (preg_match('/>=?\s*v?(\d+(?:\.\d+)*)/', $range, $m) && ($lowest === null || version_compare($m[1], $lowest, '<'))) {
                $lowest = $m[1];
            }
            $rows[] = ['package' => 'php/'.(string) ($v['package']['name'] ?? 'php'), 'range' => $range, 'fixed' => $v['patched_versions'] ?? null, 'installed' => $php, 'installed_affected' => $hit];
        }
        if (! $any && $lowest !== null && version_compare($php, $lowest, '<')) {
            $rows[] = ['note' => '導入 PHP '.$php.' は記載範囲より古い系列（サポート終了）。修正版が提供されないため、影響の有無は本文で確認してください'];
        }

        return [array_slice($rows, 0, 20), $any];
    }

    /** CVSS 基本値。php-src は v4 だけを付けることが多い（cvss は空で cvss_severities に入る） */
    private function score(array $a): ?float
    {
        foreach ([$a['cvss']['score'] ?? null, $a['cvss_severities']['cvss_v4']['score'] ?? null, $a['cvss_severities']['cvss_v3']['score'] ?? null] as $s) {
            if ($s !== null && $s !== '') {
                return (float) $s;
            }
        }

        return null;
    }

    private function nextLink(string $link): ?string
    {
        return preg_match('/<([^>]+)>;\s*rel="next"/', $link, $m) ? $m[1] : null;
    }
}
