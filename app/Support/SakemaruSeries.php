<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Customer-facing navigation and shared bookmarks use the same service list. */
final class SakemaruSeries
{
    private const SYSTEMS = [
        'core' => ['勘定衆', '基幹業務システム'],
        'search' => ['千里眼', '高度検索システム'],
        'wms' => ['蔵', '倉庫管理システム'],
        'trade' => ['乃蓮', '取引管理システム'],
        'delivery' => ['飛脚', '配送管理システム'],
    ];

    private array $enabled = [];

    public function __construct(?object $settings, bool $catalog = false)
    {
        foreach (self::SYSTEMS as $key => $_) {
            if ($key === 'core' || $catalog || ($settings?->{"has_sakemaru_{$key}"} ?? false)) {
                $this->enabled[$key] = true;
            }
        }
    }

    public static function current(): self
    {
        $clientId = config('client.id');
        $query = DB::connection('sakemaru')->table('client_settings')
            ->select(['has_sakemaru_search', 'has_sakemaru_wms', 'has_sakemaru_trade', 'has_sakemaru_delivery'])
            ->orderBy('id');

        if ($clientId !== null && $clientId !== '') {
            return new self($query->where('client_id', $clientId)->first());
        }

        // Older single-customer installs may not set CLIENT_ID. Never pick among multiple tenants.
        $rows = $query->limit(2)->get();

        return new self($rows->count() === 1 ? $rows->first() : null);
    }

    public function links(string $current, string $origin): array
    {
        $parts = parse_url($origin);
        $scheme = $parts['scheme'] ?? 'https';
        $base = self::baseHost($parts['host'] ?? 'localhost');
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $links = [];

        foreach (self::SYSTEMS as $key => [$name, $description]) {
            if ($current === $key || ! isset($this->enabled[$key])) {
                continue;
            }

            $host = $key === 'core' ? $base : $key.'.'.$base;
            $links[$key] = [
                'system' => $key,
                'label' => '酒丸'.$name,
                'desc' => $description,
                'url' => $scheme.'://'.$host.$port,
            ];
        }

        return $links;
    }

    public static function systemFor(string $url, string $appHost): ?string
    {
        $base = self::baseHost($appHost);
        $parts = parse_url($url);
        if ($base === '' || isset($parts['user']) || ! isset($parts['host'])) {
            return null;
        }

        $host = strtolower($parts['host']);
        foreach (self::SYSTEMS as $key => $_) {
            if ($host === ($key === 'core' ? $base : $key.'.'.$base)) {
                return $key;
            }
        }

        return null;
    }

    public static function brand(string $system): string
    {
        return self::SYSTEMS[$system][0];
    }

    public function allowsBookmark(string $url, string $appHost): bool
    {
        return isset($this->enabled[self::systemFor($url, $appHost)]);
    }

    private static function baseHost(string $host): string
    {
        return preg_replace('/^(trade|search|wms|delivery|insights)\./', '', strtolower($host));
    }
}
