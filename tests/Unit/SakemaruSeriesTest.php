<?php

namespace Tests\Unit;

use App\Support\SakemaruSeries;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SakemaruSeriesTest extends TestCase
{
    private const SERVICES = ['search', 'wms', 'trade', 'delivery'];

    public static function subscriptions(): iterable
    {
        for ($mask = 0; $mask < 16; $mask++) {
            $enabled = [];
            foreach (self::SERVICES as $bit => $key) {
                if ($mask & (1 << $bit)) {
                    $enabled[] = $key;
                }
            }
            yield 'services '.$mask => [$enabled];
        }
    }

    #[DataProvider('subscriptions')]
    public function test_menu_and_bookmarks_follow_the_same_subscription(array $enabled): void
    {
        $settings = new \stdClass();
        $blocked = ['documents', 'knowledge', 'insights'];
        foreach ($blocked as $key) {
            $settings->{'has_sakemaru_'.$key} = 1;
        }
        foreach (self::SERVICES as $key) {
            $settings->{'has_sakemaru_'.$key} = (int) in_array($key, $enabled, true);
        }

        $series = new SakemaruSeries($settings);
        $allowed = ['core', ...$enabled];
        foreach (['core', ...self::SERVICES, 'insights'] as $current) {
            $host = ($current === 'core' ? '' : $current.'.').'sakemaru.test';
            $links = $series->links($current, 'https://'.$host.':8443');
            self::assertSame(array_values(array_diff($allowed, [$current])), array_keys($links));

            foreach (['core', ...self::SERVICES, ...$blocked] as $key) {
                $origin = 'https://'.($key === 'core' ? '' : $key.'.').'sakemaru.test:8443';
                self::assertSame(in_array($key, $allowed, true), $series->allowsBookmark($origin.'/admin?q=a', $host));
                if (isset($links[$key])) {
                    self::assertSame($origin, $links[$key]['url']);
                    self::assertFileExists(__DIR__.'/../../public/images/bookmarks/'.$key.'.svg');
                }
            }
        }
    }

    public function test_missing_settings_and_unrecognized_hosts_do_not_expose_services(): void
    {
        $series = new SakemaruSeries(null);
        self::assertSame([], $series->links('core', 'https://sakemaru.test'));
        self::assertSame(['core'], array_keys($series->links('wms', 'https://wms.sakemaru.test')));
        self::assertFalse($series->allowsBookmark('https://trade.sakemaru.test.evil.test/', 'sakemaru.test'));
        self::assertFalse($series->allowsBookmark('https://other@sakemaru.test/', 'sakemaru.test'));
    }
}
