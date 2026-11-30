<?php

declare(strict_types=1);

namespace McoreServices\TeamleaderSDK\Webhooks;

use Illuminate\Routing\Route;
use McoreServices\TeamleaderSDK\Exceptions\ConfigurationException;

/**
 * The webhook URL of each connection, and the token in it.
 *
 * Teamleader does not sign webhook deliveries, so the URL carries the proof:
 *
 *     https://app.test/webhooks/teamleader/{connection}/{token}
 *
 * The token is an HMAC of the connection name, keyed with
 * `teamleader.webhooks.secret` or, when that is empty, APP_KEY. Nothing is
 * stored: the token is computed again on every delivery. Rotating the key
 * changes every URL; tokens made with a key in `app.previous_keys` are still
 * accepted until `teamleader:webhooks:sync` has registered the new ones.
 */
final class WebhookUrls
{
    /** Name of the route Route::teamleaderWebhooks() registers (before any group prefix) */
    public const ROUTE = 'teamleader.webhooks';

    /** The token in a connection's URL */
    public static function token(string $connection): string
    {
        return self::tokenWith(self::keys()[0], $connection);
    }

    /** Whether a token belongs to a connection — with the current key or a previous one */
    public static function verify(string $connection, string $token): bool
    {
        foreach (self::keys() as $key) {
            if (hash_equals(self::tokenWith($key, $connection), $token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The URL to register for a connection
     *
     * @throws ConfigurationException When no route is registered and no URL configured
     */
    public static function for(string $connection): string
    {
        return self::base().'/'.rawurlencode($connection).'/'.self::token($connection);
    }

    /**
     * Every URL of this application starts with this: `teamleader.webhooks.url`
     * when set (a tunnel or a public host other than APP_URL), otherwise the
     * route's own URL.
     *
     * @throws ConfigurationException When no route is registered and no URL configured
     */
    public static function base(): string
    {
        $configured = config('teamleader.webhooks.url');

        if (is_string($configured) && $configured !== '') {
            return rtrim($configured, '/');
        }

        $route = self::route();

        if ($route === null) {
            throw new ConfigurationException(
                'The Teamleader webhook route is not registered. Add Route::teamleaderWebhooks(\'/webhooks/teamleader\') '
                .'to routes/api.php (or routes/web.php), or set TEAMLEADER_WEBHOOKS_URL.'
            );
        }

        $placeholder = app('url')->toRoute($route, ['connection' => '__connection__', 'token' => '__token__'], true);

        return rtrim(substr($placeholder, 0, (int) strpos($placeholder, '/__connection__')), '/');
    }

    /**
     * The route Route::teamleaderWebhooks() registered — found by its
     * controller, so a name prefix on a route group does not hide it.
     */
    public static function route(): ?Route
    {
        $routes = app('router')->getRoutes();

        if ($routes->hasNamedRoute(self::ROUTE)) {
            return $routes->getByName(self::ROUTE);
        }

        foreach ($routes->getRoutes() as $route) {
            if (str_starts_with($route->getActionName(), WebhookController::class)) {
                return $route;
            }
        }

        return null;
    }

    /**
     * The connection name in a URL of this application, or null for any
     * other URL — so `teamleader:webhooks:sync` never touches webhooks
     * registered by something else.
     */
    public static function connectionIn(string $url, ?string $base = null): ?string
    {
        $base ??= self::base();
        $prefix = rtrim($base, '/').'/';

        if (! str_starts_with($url, $prefix)) {
            return null;
        }

        $rest = explode('/', substr($url, strlen($prefix)));

        if (count($rest) !== 2 || $rest[0] === '' || $rest[1] === '') {
            return null;
        }

        return rawurldecode($rest[0]);
    }

    /** @return non-empty-list<string> The current key first */
    private static function keys(): array
    {
        $secret = config('teamleader.webhooks.secret');

        if (is_string($secret) && $secret !== '') {
            return [$secret];
        }

        $key = config('app.key');

        if (! is_string($key) || $key === '') {
            throw new ConfigurationException(
                'Teamleader webhook URLs need a key: set APP_KEY (php artisan key:generate) or TEAMLEADER_WEBHOOKS_SECRET.'
            );
        }

        $previous = array_values(array_filter((array) config('app.previous_keys', []), fn ($k) => is_string($k) && $k !== ''));

        return [$key, ...$previous];
    }

    private static function tokenWith(string $key, string $connection): string
    {
        return substr(hash_hmac('sha256', 'teamleader-webhook|'.$connection, $key), 0, 40);
    }
}
