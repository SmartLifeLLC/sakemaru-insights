<?php

namespace App\Monitoring\Advisories\Sources;

use App\Monitoring\Advisories\AdvisoryRecord;
use App\Monitoring\Advisories\Environment;
use Carbon\CarbonImmutable;

/**
 * NVD CVE API 2.0。2 段で取得する。
 * 1. CPE: 製品ごとに CPE 前方一致（virtualMatchString）と最終更新日の範囲。
 * 2. CPE 未付与: NVD の分析前（公開から数日〜数週間）は CPE が無く 1 に一致しないため、製品名キーワード＋公開日の範囲で引き、
 *    採番機関（CNA）と本文の製品名が一致し、まだ CPE が無いものだけ保存する（導入版の照合はできない）。
 * API キー無しは 5 回/30 秒の公開制限があるため、呼び出し間隔を空ける。
 */
class NvdSource extends BaseSource
{
    private bool $called = false;

    public function key(): string
    {
        return 'nvd';
    }

    public function fetch(CarbonImmutable $since, CarbonImmutable $now, Environment $env): array
    {
        $this->called = false;
        $out = [];
        // 期間は最大 120 日
        $start = max($since, $now->subDays(119));
        $range = fn (string $prefix) => [$prefix.'StartDate' => $start->format('Y-m-d\TH:i:s.000\Z'), $prefix.'EndDate' => $now->format('Y-m-d\TH:i:s.000\Z')];
        // 最終更新日で絞ると古い CVE の軽微な更新（CVSS・CPE の修正）が大量に混ざるため、公開が新しいものだけ保存する。
        // 基準を取得期間（前回取得の 1 日前）にすると、公開の数日後に CPE が付いた CVE を永久に取りこぼすので、公開からの日数で切る。
        $oldest = $now->subDays(max(1, (int) config('monitoring.advisories.nvd_max_age_days', 120)));
        foreach ($this->products() as $product => $p) {
            if (empty($p['cpe'])) {
                continue;
            }
            $r = $this->query(['virtualMatchString' => $p['cpe']] + $range('lastMod') + ['resultsPerPage' => 200], 'NVD '.$product);
            foreach ((array) $r->json('vulnerabilities', []) as $v) {
                $cve = $v['cve'] ?? [];
                $id = (string) ($cve['id'] ?? '');
                $publishedAt = $this->publishedAt($cve);
                if ($id === '' || ($publishedAt && $publishedAt->lt($oldest))) {
                    continue;
                }
                $affected = [];
                foreach ((array) ($cve['configurations'] ?? []) as $conf) {
                    foreach ((array) ($conf['nodes'] ?? []) as $node) {
                        foreach ((array) ($node['cpeMatch'] ?? []) as $m) {
                            if (! empty($m['vulnerable']) && str_starts_with((string) ($m['criteria'] ?? ''), $p['cpe'])) {
                                $affected[] = array_filter(['cpe' => $m['criteria'], 'from' => $m['versionStartIncluding'] ?? null, 'to_excl' => $m['versionEndExcluding'] ?? null, 'to_incl' => $m['versionEndIncluding'] ?? null]);
                            }
                        }
                    }
                }
                $installedAffected = $product === 'php' ? $this->phpAffected($affected, $env->phpVersion()) : false;
                $out[$id.'|'.$product] = $this->record($cve, $id, $product, array_slice($affected, 0, 20), $publishedAt, $installedAffected);
            }
        }
        $seen = array_fill_keys(array_map(fn (AdvisoryRecord $r) => $r->externalId, $out), true);
        foreach ($this->products() as $product => $p) {
            $pending = (array) ($p['nvd_pending'] ?? []);
            $keyword = (string) ($pending['keyword'] ?? '');
            $cnas = array_map('strtolower', (array) ($pending['cna'] ?? []));
            if ($keyword === '' || $cnas === []) {
                continue;
            }
            $r = $this->query(['keywordSearch' => $keyword, 'keywordExactMatch' => ''] + $range('pub') + ['resultsPerPage' => 500], 'NVD '.$product.'（CPE 未付与）');
            foreach ((array) $r->json('vulnerabilities', []) as $v) {
                $cve = $v['cve'] ?? [];
                $id = (string) ($cve['id'] ?? '');
                // キーワード検索は他製品が大量に混ざる → 採番機関と本文の製品名で絞る。CPE が付いた後は 1 段目に任せる
                if ($id === '' || isset($seen[$id]) || ! empty($cve['configurations'])
                    || ! in_array(strtolower((string) ($cve['sourceIdentifier'] ?? '')), $cnas, true)
                    || stripos($this->description($cve), $keyword) === false) {
                    continue;
                }
                $out[$id.'|'.$product] = $this->record($cve, $id, $product, [['note' => 'CPE 未付与（NVD の分析前）。製品名と採番機関の一致で検出。導入版の照合は未実施']], $this->publishedAt($cve), false);
            }
        }

        return array_values($out);
    }

    /** @param array<string,mixed> $query */
    private function query(array $query, string $what): \Illuminate\Http\Client\Response
    {
        $key = $this->secret('nvd_api_key_env');
        if ($this->called && $key === null && ! app()->runningUnitTests()) {
            sleep(6);
        }
        $this->called = true;
        $req = $this->http()->acceptJson();
        if ($key !== null) {
            $req = $req->withHeaders(['apiKey' => $key]);
        }

        return $this->get($req, $this->endpoint(), $query, $what);
    }

    private function publishedAt(array $cve): ?CarbonImmutable
    {
        return isset($cve['published']) ? CarbonImmutable::parse($cve['published'], 'UTC') : null;
    }

    private function description(array $cve): string
    {
        return (string) (collect((array) ($cve['descriptions'] ?? []))->firstWhere('lang', 'en')['value'] ?? '');
    }

    /** @param array<int,array<string,mixed>> $affected */
    private function record(array $cve, string $id, string $product, array $affected, ?CarbonImmutable $publishedAt, bool $installedAffected): AdvisoryRecord
    {
        $desc = $this->description($cve);
        [$score, $sev] = $this->metrics((array) ($cve['metrics'] ?? []));

        return new AdvisoryRecord(
            'nvd', $id, $id, $id.' '.mb_substr($desc, 0, 160), $desc, $sev, $score,
            'https://nvd.nist.gov/vuln/detail/'.$id, [$product], $affected,
            $publishedAt,
            isset($cve['lastModified']) ? CarbonImmutable::parse($cve['lastModified'], 'UTC') : null,
            false, $installedAffected,
        );
    }

    /** @return array{0:?float,1:string} */
    private function metrics(array $metrics): array
    {
        foreach (['cvssMetricV40', 'cvssMetricV31', 'cvssMetricV30', 'cvssMetricV2'] as $k) {
            $m = $metrics[$k][0]['cvssData'] ?? null;
            if ($m && isset($m['baseScore'])) {
                $score = (float) $m['baseScore'];

                return [$score, AdvisoryRecord::normalizeSeverity($m['baseSeverity'] ?? $metrics[$k][0]['baseSeverity'] ?? null, $score)];
            }
        }

        return [null, 'UNKNOWN'];
    }

    private function phpAffected(array $affected, string $php): bool
    {
        foreach ($affected as $a) {
            $from = $a['from'] ?? null;
            $toEx = $a['to_excl'] ?? null;
            $toIn = $a['to_incl'] ?? null;
            if ($from === null && $toEx === null && $toIn === null) {
                continue;
            }
            $ok = ($from === null || version_compare($php, $from, '>=')) && ($toEx === null || version_compare($php, $toEx, '<')) && ($toIn === null || version_compare($php, $toIn, '<='));
            if ($ok) {
                return true;
            }
        }

        return false;
    }
}
