<?php

declare(strict_types=1);

namespace McoreServices\TeamleaderSDK\Console\Commands;

use Illuminate\Console\Command;
use McoreServices\TeamleaderSDK\Connections\ConnectionManager;
use McoreServices\TeamleaderSDK\Exceptions\ConfigurationException;
use McoreServices\TeamleaderSDK\Resources\Other\Webhooks;
use McoreServices\TeamleaderSDK\TeamleaderSDK;
use McoreServices\TeamleaderSDK\Webhooks\EventMap;
use McoreServices\TeamleaderSDK\Webhooks\Events\WebhookReceived;
use McoreServices\TeamleaderSDK\Webhooks\WebhookUrls;
use Throwable;

/**
 * Make each connection's registered webhooks match the configuration.
 *
 * Per connection: registers the configured types on the connection's URL,
 * unregisters types on that URL that are no longer configured, and removes
 * this application's old URLs for the connection (after APP_KEY or the
 * secret changed, or the connection was renamed). URLs that do not start with
 * this application's webhook route are never touched. Running it twice
 * changes nothing the second time.
 */
class WebhooksSyncCommand extends Command
{
    protected $signature = 'teamleader:webhooks:sync
                            {--connection=* : Only these connections (repeatable); default: every connected connection}
                            {--dry-run : Show what would change; send nothing}
                            {--suggest : List the webhook types your listeners handle, and stop}';

    protected $description = 'Register the configured Teamleader webhook types on each connection, and remove what is no longer wanted';

    public function handle(ConnectionManager $manager): int
    {
        if ($this->option('suggest')) {
            return $this->suggest();
        }

        try {
            $base = WebhookUrls::base();
        } catch (ConfigurationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (! str_starts_with($base, 'https://')) {
            $this->error("Teamleader only calls https URLs, and the webhook route is at {$base}. "
                .'Set APP_URL to the public https URL, or TEAMLEADER_WEBHOOKS_URL (an https tunnel in development).');

            return self::FAILURE;
        }

        $names = $this->connections($manager);

        if ($names === []) {
            $this->line('No connected Teamleader connections. Connect one first, or pass --connection=<name>.');

            return self::SUCCESS;
        }

        // Every connection's types are checked before anything is sent
        $wanted = [];

        foreach ($names as $name) {
            $types = $this->typesFor($name);
            $unknown = array_values(array_diff($types, Webhooks::EVENT_TYPES));

            if ($unknown !== []) {
                $this->error("Unknown webhook type(s) for '{$name}': ".implode(', ', $unknown)
                    .'. The accepted types are listed on the Webhooks reference page.');

                return self::FAILURE;
            }

            $wanted[$name] = $types;
        }

        $dryRun = (bool) $this->option('dry-run');
        // A URL of a connection in this list is never removed as "old"
        $known = array_values(array_unique([...$manager->names(), ...$names]));
        $failures = 0;

        if ($dryRun) {
            $this->line('<comment>Dry run: nothing is sent.</comment>');
        }

        foreach ($names as $name) {
            if (! $manager->isConfigured($name)) {
                $this->line("<fg=yellow>{$name}</>: not configured — skipped");

                continue;
            }

            try {
                $sdk = $manager->connection($name);
                $plan = $this->plan($sdk, $name, $base, $wanted[$name], $known);

                $this->report($name, $plan);

                if (! $dryRun) {
                    $this->apply($sdk, $plan);
                }
            } catch (Throwable $e) {
                $failures++;
                $this->line("<fg=red>{$name}</>: failed — ".$e->getMessage());
            }
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * What has to change on one connection.
     *
     * @param  list<string>  $wanted
     * @param  list<string>  $known  Every connection name this application has
     * @return array{url: string, register: list<string>, unregister: list<string>, stale: array<string, list<string>>, current: list<string>}
     */
    private function plan(TeamleaderSDK $sdk, string $name, string $base, array $wanted, array $known): array
    {
        $url = WebhookUrls::for($name);
        $current = [];
        $stale = [];

        foreach ($sdk->webhooks()->list()['data'] ?? [] as $hook) {
            $hookUrl = is_string($hook['url'] ?? null) ? $hook['url'] : '';
            $types = array_values(array_filter((array) ($hook['types'] ?? []), 'is_string'));

            if ($hookUrl === $url) {
                $current = [...$current, ...$types];

                continue;
            }

            $owner = WebhookUrls::connectionIn($hookUrl, $base);

            // Not this application's, or another connection's on the same account
            if ($owner === null || ($owner !== $name && in_array($owner, $known, true))) {
                continue;
            }

            if ($types !== []) {
                $stale[$hookUrl] = $types;
            }
        }

        $current = array_values(array_unique($current));

        return [
            'url' => $url,
            'register' => array_values(array_diff($wanted, $current)),
            'unregister' => array_values(array_diff($current, $wanted)),
            'stale' => $stale,
            'current' => $current,
        ];
    }

    /** @param  array{url: string, register: list<string>, unregister: list<string>, stale: array<string, list<string>>, current: list<string>}  $plan */
    private function apply(TeamleaderSDK $sdk, array $plan): void
    {
        if ($plan['register'] !== []) {
            $sdk->webhooks()->register($plan['url'], $plan['register']);
        }

        if ($plan['unregister'] !== []) {
            $sdk->webhooks()->unregister($plan['url'], $plan['unregister']);
        }

        foreach ($plan['stale'] as $url => $types) {
            $sdk->webhooks()->unregister($url, $types);
        }
    }

    /** @param  array{url: string, register: list<string>, unregister: list<string>, stale: array<string, list<string>>, current: list<string>}  $plan */
    private function report(string $name, array $plan): void
    {
        $this->line("<info>{$name}</info>  {$plan['url']}");

        if ($plan['register'] === [] && $plan['unregister'] === [] && $plan['stale'] === []) {
            $this->line('  up to date ('.count($plan['current']).' types)');

            return;
        }

        if ($plan['register'] !== []) {
            $this->line('  <fg=green>register</>   '.implode(', ', $plan['register']));
        }

        if ($plan['unregister'] !== []) {
            $this->line('  <fg=yellow>unregister</> '.implode(', ', $plan['unregister']));
        }

        foreach ($plan['stale'] as $url => $types) {
            $this->line("  <fg=yellow>remove old URL</> {$url} (".count($types).' types)');
        }
    }

    /** @return list<string> --connection, or every connected connection */
    private function connections(ConnectionManager $manager): array
    {
        $given = array_values(array_filter((array) $this->option('connection'), fn ($name) => is_string($name) && $name !== ''));

        if ($given !== []) {
            return $given;
        }

        $names = [];

        foreach ($manager->statuses() as $name => $status) {
            if ($status['status'] === ConnectionManager::STATUS_CONNECTED) {
                $names[] = $name;
            } elseif ($status['configured']) {
                $this->line("<fg=yellow>{$name}</>: {$status['status']} — skipped");
            }
        }

        return $names;
    }

    /** @return list<string> teamleader.webhooks.connections.{name}, else teamleader.webhooks.types */
    private function typesFor(string $name): array
    {
        $perConnection = config('teamleader.webhooks.connections');
        $types = is_array($perConnection) && array_key_exists($name, $perConnection)
            ? $perConnection[$name]
            : config('teamleader.webhooks.types', []);

        $types = array_values(array_unique(array_filter((array) $types, fn ($type) => is_string($type) && $type !== '')));
        sort($types);

        return $types;
    }

    private function suggest(): int
    {
        $events = app('events');
        $listened = method_exists($events, 'getRawListeners') ? array_keys($events->getRawListeners()) : [];

        $types = [];

        foreach ($listened as $event) {
            $type = EventMap::typeOf((string) $event);

            if ($type !== null) {
                $types[] = $type;
            }
        }

        sort($types);

        if (in_array(WebhookReceived::class, $listened, true)) {
            $this->line('A listener handles WebhookReceived — every type — so the list below only covers the typed events.');
        }

        if ($types === []) {
            $this->line('No listeners for the typed webhook events (InvoiceBooked, DealWon, …) are registered.');

            return self::SUCCESS;
        }

        $missing = array_values(array_diff($types, (array) config('teamleader.webhooks.types', [])));

        $this->line('Your listeners handle these types. In config/teamleader.php:');
        $this->newLine();
        $this->line("    'webhooks' => [");
        $this->line("        'types' => [");

        foreach ($types as $type) {
            $this->line("            '{$type}',");
        }

        $this->line('        ],');
        $this->line('    ],');

        if ($missing !== []) {
            $this->newLine();
            $this->line('<fg=yellow>Not in teamleader.webhooks.types yet:</> '.implode(', ', $missing));
        }

        return self::SUCCESS;
    }
}
