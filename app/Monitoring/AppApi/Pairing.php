<?php

namespace App\Monitoring\AppApi;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * A one-time locator is the only ticket material sent to the server.
 * The decryption key stays on the operator's two terminals.
 */
final class Pairing
{
    public static function ticketKey(string $node): string
    {
        return 'meter-ticket-'.substr(Access::source($node, 'recovery'), 0, 48);
    }

    public static function issue(string $number, string $host): string
    {
        $node = 'api-'.$number;
        $cfg = config('app_api_monitor.nodes.'.$node);
        $bundle = ['host' => $host, 'company' => config('app_api_monitor.company'), 'node' => $number,
            'scope' => config('app_api_monitor.scope'), 'epoch' => $cfg['epoch'],
            'usage' => $cfg['usage'][0], 'recovery' => $cfg['recovery'][0]];
        $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = $nonce.sodium_crypto_secretbox(json_encode($bundle, JSON_THROW_ON_ERROR), $nonce, $key);
        $ticket = ['locator' => hash('sha256', $key), 'until' => time() + 3600, 'epoch' => $cfg['epoch'], 'box' => base64_encode($box)];
        DB::connection('monitor_store')->table('monitor_secrets')->updateOrInsert(
            ['secret_key' => self::ticketKey($node)],
            ['value_encrypted' => Crypt::encryptString(json_encode($ticket, JSON_THROW_ON_ERROR)), 'updated_at' => now('UTC')]
        );

        return 'M1-'.$number.'-'.bin2hex($key).'@'.$host;
    }

    public function __invoke(Request $request): Response
    {
        $headers = ['Cache-Control' => 'no-store, private', 'Content-Type' => 'application/octet-stream'];
        $reject = static fn () => response('', 403, $headers);
        try {
            $body = $request->getContent();
            if (! $request->isSecure() || ! $request->isMethod('POST') || ! Access::configured()
                || config('app.debug') || $request->getQueryString() !== null
                || ! preg_match('/^api-([12]) ([0-9a-f]{64})$/D', $body, $parts)) {
                return $reject();
            }
            $node = 'api-'.$parts[1];
            $db = DB::connection('monitor_store');
            $box = $db->transaction(static function () use ($db, $node, $parts) {
                $q = $db->table('monitor_secrets')->where('secret_key', self::ticketKey($node));
                $row = (clone $q)->lockForUpdate()->first();
                if (! $row) {
                    return null;
                }
                $ticket = json_decode(Crypt::decryptString($row->value_encrypted), true, 5, JSON_THROW_ON_ERROR);
                if ($ticket['until'] <= time()) {
                    $q->delete();

                    return null;
                }
                if ($ticket['epoch'] !== config('app_api_monitor.nodes.'.$node.'.epoch')) {
                    return null;
                }
                if (! hash_equals($ticket['locator'], $parts[2]) || $q->delete() !== 1) {
                    return null;
                }

                return $ticket['box'];
            });

            return $box === null ? $reject() : response($box, 200, $headers);
        } catch (Throwable) {
            return $reject();
        }
    }
}
