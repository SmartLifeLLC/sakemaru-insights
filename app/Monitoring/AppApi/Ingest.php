<?php

namespace App\Monitoring\AppApi;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class Ingest
{
    public function __invoke(Request $request, string $stream): Response
    {
        try {
            $raw = $request->getContent();
            if (strlen($raw) > ($stream === 'usage' ? 96 : 64) * 1024) {
                return response('', 413);
            }
            $id = (string) $request->header('X-Meter-Key');
            $stamp = (string) $request->header('X-Meter-Time');
            $nonce = (string) $request->header('X-Meter-Nonce');
            $signature = (string) $request->header('X-Meter-Signature');
            $now = now()->getTimestamp();
            if (! Access::configured() || ! $request->isJson() || $request->getQueryString() !== null
                || ! preg_match('/^(api-[12])-(usage|recovery)$/D', $id, $m) || $m[2] !== $stream
                || ! preg_match('/^[0-9]{10}$/D', $stamp) || abs($now - (int) $stamp) > 300
                || ! preg_match('/^[0-9a-f]{32}$/D', $nonce)) {
                return response('', 401);
            }
            $node = $m[1];
            $config = config('app_api_monitor.nodes.'.$node);
            $signed = implode("\n", ['v1', $id, $stamp, $nonce, 'POST', '/'.$request->path(), $raw]);
            $ok = false;
            foreach ($config[$stream] as $key) {
                if (is_string($key) && preg_match('/^[a-f0-9]{64}$/D', $key)
                    && hash_equals(hash_hmac('sha256', $signed, $key), $signature)) {
                    $ok = true;
                }
            }
            if (! $ok) {
                return response('', 401);
            }
            $keys = [];
            foreach (config('app_api_monitor.nodes') as $settings) {
                foreach (array_merge($settings['usage'], $settings['recovery']) as $credential) {
                    if (! $credential) {
                        continue;
                    }
                    if (in_array($credential, $keys, true)) {
                        return response('', 403);
                    }
                    $keys[] = $credential;
                }
            }
            $epoch = $config['epoch'];
            $records = Protocol::parse($raw, $stream, (string) $config['epoch'], $now);
            $source = Access::source($node, $stream);
            $db = DB::connection('monitor_store');
            $result = $db->transaction(function () use ($db, $source, $epoch, $records, $nonce, $now) {
                $db->table('monitor_api_nodes')->insertOrIgnore(['source' => $source]);
                $state = $db->table('monitor_api_nodes')->where('source', $source)->lockForUpdate()->first();
                $q = $db->table('monitor_api_nonces')->where('source', $source);
                if ((clone $q)->where('at', '>', $now - 60)->count() >= 30) {
                    return 429;
                }
                if (! $db->table('monitor_api_nonces')->insertOrIgnore(['source' => $source, 'nonce' => $nonce, 'at' => $now])) {
                    return 401;
                }
                foreach ($records as $r) {
                    $gap = $r['gap'] ?? 0;
                    unset($r['gap']);
                    if ($r['kind'] === 'state') {
                        if ($state->epoch === $epoch && $r['seq'] < (int) $state->seq) {
                            return 409;
                        }
                        if ($state->epoch === $epoch && $r['seq'] === (int) $state->seq && $state->snapshot !== json_encode($r, JSON_THROW_ON_ERROR)) {
                            $db->table('monitor_api_nodes')->where('source', $source)->update(['snapshot' => null]);

                            return 409;
                        }
                        if ($state->epoch !== $epoch || $r['seq'] > $state->seq) {
                            $state->seq = $r['seq'];
                            $db->table('monitor_api_nodes')->where('source', $source)->update([
                                'epoch' => $epoch, 'received' => $now, 'seq' => $r['seq'], 'snapshot' => json_encode($r, JSON_THROW_ON_ERROR)]);
                        }
                    } elseif ($r['kind'] === 'usage') {
                        $this->usage($source, $r + ['gap' => $gap], $now);
                    } else {
                        $this->event($source, $epoch, $r, $now, $gap);
                    }
                }

                return 200;
            }, 3);
            if ($records && $result === 200 && $stream === 'usage' && $records[0]['revision'] > 1) {
                Report::invalidate();
            }

            return $result === 200 ? response()->json(['accepted' => true]) : response('', $result);
        } catch (\InvalidArgumentException|\JsonException) {
            return response('', 422);
        } catch (\UnexpectedValueException) {
            return response('', 403);
        } catch (\DomainException) {
            return response('', 409);
        } catch (Throwable) {
            // No exception context or submitted data in generic monitoring logs.
            return response('', 503);
        }
    }

    private function event(string $source, string $epoch, array $r, int $now, int $gap): void
    {
        $db = DB::connection('monitor_store');
        $old = $db->table('monitor_api_events')->where(['source' => $source, 'epoch' => $epoch, 'seq' => $r['seq']])->value('payload');
        if ($old !== null) {
            $saved = json_decode($old, true, 9, JSON_THROW_ON_ERROR);
            unset($saved['gap']);
            if ($saved != $r) {
                throw new \DomainException;
            }

            return;
        }
        $db->table('monitor_api_events')->insert(['source' => $source, 'epoch' => $epoch, 'seq' => $r['seq'], 'at' => $r['at'],
            'received' => $now, 'boot' => $r['boot'], 'attempt' => $r['attempt'] ?? null,
            'mode' => $r['mode'] ?? null, 'outcome' => $r['outcome'] ?? 'change', 'payload' => json_encode($r + ['gap' => $gap], JSON_THROW_ON_ERROR)]);
    }

    private function usage(string $source, array $r, int $now): void
    {
        $query = fn () => DB::connection('monitor_store')->table('monitor_api_windows');
        $new = Vectors::frame($r);
        $old = null;
        $digest = hash('sha256', json_encode($new, JSON_THROW_ON_ERROR));
        $new['gap'] = $r['gap'];
        foreach ([300, 3600, 86400] as $seconds) {
            $offset = $seconds === 86400 ? 32400 : 0;
            $at = intdiv($r['at'] + $offset, $seconds) * $seconds - $offset;
            $key = compact('source', 'seconds', 'at');
            $before = $query()->where($key)->first();
            $v = $new;
            if ($seconds === 300 && $before) {
                if ($before->revision > $r['revision']) {
                    return;
                }
                if ($before->revision == $r['revision']) {
                    if ($before->digest !== $digest) {
                        throw new \DomainException;
                    }

                    return;
                }
                $old = json_decode($before->payload, true, 9, JSON_THROW_ON_ERROR);
                if ($new['verified'] < $old['verified'] || $new['full'] < $old['full']) {
                    throw new \DomainException;
                }
            }
            if ($seconds !== 300) {
                $v = $before ? json_decode($before->payload, true, 9, JSON_THROW_ON_ERROR) : Vectors::blank();
                if ($old && ! $before) {
                    throw new \RuntimeException;
                }
                if ($old) {
                    Vectors::merge($v, $old, -1);
                }
                Vectors::merge($v, $new);
            }
            $values = ['received' => $now, 'revision' => $seconds === 300 ? $r['revision'] : ($before->revision ?? 0) + 1,
                'digest' => $digest, 'payload' => json_encode($v, JSON_THROW_ON_ERROR)];
            if ($before) {
                $query()->where('id', $before->id)->update($values);
            } else {
                $query()->insert($key + $values);
            }
        }
    }
}
