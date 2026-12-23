<?php

namespace App\Monitoring\AppApi;

use App\Auth\InsightsWebUsers;
use App\Monitoring\Services\AuditService;
use App\Monitoring\Services\MonitorAccess;

final class Access
{
    public static function configured(): bool
    {
        $c = config('app_api_monitor');

        return ! empty($c['deployment']) && ! empty($c['environment'])
            && $c['deployment'] === config('monitoring.deployment.id')
            && $c['environment'] === config('monitoring.deployment.environment')
            && is_string($c['company']) && is_string($c['scope']) && preg_match('/^[1-9][0-9]*$/D', $c['company'])
            && preg_match('/^[a-z0-9-]{8,48}$/D', (string) $c['scope']);
    }

    public static function can(string $stream): bool
    {
        $user = auth()->user();
        $id = config('app_api_monitor.'.$stream);

        return $user && self::configured() && in_array($stream, ['usage', 'recovery'], true)
            && is_string($id) && preg_match('/^[1-9][0-9]*$/D', $id) && (string) $user->getAuthIdentifier() === $id
            && (string) $user->client_id === (string) config('app_api_monitor.company')
            && in_array($user->is_active, [true, 1, '1'], true) && InsightsWebUsers::allows($user->email)
            && app(MonitorAccess::class)->can($user, MonitorAccess::VIEW, 'APP_API');
    }

    public static function source(string $alias, string $stream): string
    {
        $c = config('app_api_monitor');

        return hash('sha256', json_encode([$c['deployment'], $c['environment'], $c['company'], $c['scope'],
            $alias, $stream], JSON_THROW_ON_ERROR));
    }

    public static function sources(string $stream): array
    {
        self::guard(self::can($stream));
        request()->attributes->set('monitor.api.private', true);

        return self::bindings($stream);
    }

    public static function guard(bool $allowed): void
    {
        if (! $allowed) {
            if (auth()->check()) {
                self::audit('denied', 'restricted');
            }
            abort(403);
        }
    }

    public static function bindings(string $stream): array
    {
        return array_combine(['api-1', 'api-2'], array_map(fn ($a) => self::source($a, $stream), ['api-1', 'api-2']));
    }

    public static function audit(string $action, string $target): void
    {
        app(AuditService::class)->record(['id' => auth()->id(), 'name' => 'operator'],
            'api.'.$action, 'app_api', $target, null, null);
    }
}
