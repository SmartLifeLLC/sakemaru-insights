<?php

namespace App\Monitoring\AppApi;

use InvalidArgumentException;

final class Protocol
{
    public const FEATURES = ['login', 'refresh', 'revoke', 'menus', 'navigation', 'workspace', 'sync', 'post', 'quick', 'catalog',
        'page', 'detail', 'analysis', 'bookmark', 'ledger', 'export', 'transfer', 'other'];

    public static function require(bool $ok): void
    {
        if (! $ok) {
            throw new InvalidArgumentException('invalid meter frame');
        }
    }

    private static function keys(array $r, string $required, string $optional = ''): void
    {
        $keys = explode(' ', $required);
        self::require(! array_diff($keys, array_keys($r)) && ! array_diff(array_keys($r), $keys,
            $optional === '' ? [] : explode(' ', $optional)));
    }

    private static function number(mixed $n, int $max = 4294967295): bool
    {
        return is_int($n) && $n >= 0 && $n <= $max;
    }

    private static function hex(mixed $s, int $length): bool
    {
        return is_string($s) && preg_match('/^[a-f0-9]{'.$length.'}$/D', $s);
    }

    public static function parse(string $raw, string $stream, string $epoch, int $now): array
    {
        $data = json_decode($raw, true, 9, JSON_THROW_ON_ERROR);
        self::require(is_array($data) && json_encode($data, JSON_THROW_ON_ERROR) === $raw);
        self::keys($data, 'scope epoch records', 'probe');
        if ($data['scope'] !== config('app_api_monitor.scope') || $epoch !== $data['epoch'] || ! self::hex($epoch, 32)) {
            throw new \UnexpectedValueException;
        }
        if (array_key_exists('probe', $data)) {
            self::require($data['probe'] === true && $data['records'] === []);

            return [];
        }
        self::require(is_array($data['records']) && array_is_list($data['records'])
            && count($data['records']) >= 1 && count($data['records']) <= ($stream === 'usage' ? 1 : 32));
        foreach ($data['records'] as $r) {
            self::require(is_array($r) && self::number($r['at'] ?? null, $now + 60)
                && $r['at'] >= $now - ($stream === 'usage' ? 14 : 365) * 86400
                && self::number($r['seq'] ?? null, PHP_INT_MAX) && $r['seq'] > 0
                && (! array_key_exists('gap', $r) || self::number($r['gap'])));
            if ($stream === 'usage') {
                self::usage($r, $now);
            } else {
                self::require(($r['kind'] ?? null) !== 'state' || count($data['records']) === 1);
                self::recovery($r);
            }
        }

        return $data['records'];
    }

    private static function usage(array $r, int $now): void
    {
        self::keys($r, 'at seq kind revision full loss check rows', 'gap');
        self::require($r['kind'] === 'usage' && $r['at'] % 300 === 0 && $now >= $r['at'] + 300
            && self::number($r['revision']) && $r['revision'] > 0 && is_bool($r['full'])
            && self::number($r['loss']) && (! $r['full'] || ! $r['loss'])
            && in_array($r['check'], ['match', 'mismatch', 'unknown'], true)
            && is_array($r['rows']) && array_is_list($r['rows']) && count($r['rows']) <= 128);
        $seen = [];
        foreach ($r['rows'] as $row) {
            self::require(is_array($row) && array_is_list($row) && count($row) === 3);
            [$rev,$name,$v] = $row;
            self::require(($rev === '' || self::hex($rev, 40)) && in_array($name, self::FEATURES, true)
                && ! isset($seen[$rev.':'.$name]) && is_array($v) && array_is_list($v) && count($v) === 21);
            $seen[$rev.':'.$name] = true;
            foreach ($v as $n) {
                self::require(self::number($n));
            }
            $catalog = array_sum(array_slice($v, 16, 3));
            $quick = $v[19] + $v[20];
            self::require(array_sum(array_slice($v, 7, 9)) === $v[0]
                && (! $catalog || ($name === 'catalog' && $catalog <= $v[0]))
                && (! $quick || ($name === 'quick' && $quick <= $v[0])));
        }
    }

    private static function recovery(array $r): void
    {
        $base = 'kind seq boot at ';
        self::require(self::hex($r['boot'] ?? null, 32) && strlen(json_encode($r)) <= 2048);
        if (($r['kind'] ?? null) === 'event') {
            self::keys($r, $base.'mode phase outcome attempt revision manifest duration', 'gap');
            self::require(in_array($r['mode'], ['publish', 'check', 'rollback', 'disarm', 'boot', 'cleanup'], true)
                && in_array($r['phase'], ['start', 'registration', 'guard', 'verify', 'mount', 'database', 'open', 'postcheck', 'verified', 'cleanup'], true)
                && in_array($r['outcome'], ['step', 'verified', 'armed', 'unchanged', 'checked', 'disarmed', 'failed', 'unit_ok', 'unit_final', 'unit_failed', 'skipped'], true)
                && self::hex($r['attempt'], 32) && self::number($r['duration'])
                && (($r['revision'] === null && $r['manifest'] === null) || (self::hex($r['revision'], 40) && self::hex($r['manifest'], 64))));
            $mode = $r['mode'];
            $phase = $r['phase'];
            self::require(match ($r['outcome']) {
                'unit_ok','unit_final','unit_failed' => $mode === 'cleanup' && $phase === 'cleanup',
                'verified' => $mode === 'boot' && $phase === 'verified' && $r['revision'] !== null,
                'skipped' => $mode === 'boot' && $phase === 'registration',
                'disarmed' => $mode === 'disarm' && $phase === 'registration',
                'armed','unchanged' => in_array($mode, ['publish', 'rollback'], true) && $phase === 'registration' && $r['revision'] !== null,
                'checked' => $mode === 'check' && $phase === 'verify',
                'step' => $phase === 'start' || ($mode === 'cleanup' && $phase === 'cleanup') || (in_array($mode, ['publish', 'rollback'], true) && $phase === 'registration') || ($mode === 'boot' && $phase === 'guard' && $r['revision'] !== null)
                    || (in_array($mode, ['boot', 'publish', 'rollback', 'check'], true) && in_array($phase, ['verify', 'mount', 'database', 'open', 'postcheck'], true)),
                'failed' => true,
            });

            return;
        }
        self::require(in_array($r['kind'] ?? null, ['state', 'change'], true));
        $valid = ($r['registration'] ?? null) === 'valid';
        self::keys($r, $base.'registration uptime timer running manifest checked permit service loss'.
            ($valid ? ' same registered approved previous attempted' : ''), 'gap');
        self::require(self::number($r['uptime']) && self::number($r['loss'])
            && in_array($r['timer'], ['unknown', 'enabled_active', 'enabled_inactive', 'disabled'], true)
            && in_array($r['service'], ['unknown', 'active', 'inactive', 'failed', 'activating', 'deactivating'], true)
            && in_array($r['permit'], ['allowed', 'absent', 'unknown'], true)
            && in_array($r['registration'], ['valid', 'absent', 'unknown', 'invalid'], true)
            && (($r['running'] === null && $r['manifest'] === null && $r['checked'] === null)
                || (self::hex($r['running'], 40) && self::hex($r['manifest'], 64) && self::number($r['checked'], $r['at']))));
        if ($valid) {
            self::require(is_bool($r['same']) && self::hex($r['registered'], 40) && self::hex($r['approved'], 64));
            foreach ([$r['previous'], $r['attempted']] as $pair) {
                self::require($pair === null || (is_array($pair) && array_is_list($pair) && count($pair) === 2
                    && self::hex($pair[0], 40) && self::hex($pair[1], 64)));
            }
        }
    }
}
