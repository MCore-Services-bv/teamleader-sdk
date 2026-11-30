<?php

declare(strict_types=1);

namespace McoreServices\TeamleaderSDK\Console\Commands;

use Illuminate\Console\Command;
use McoreServices\TeamleaderSDK\Connections\ConnectionManager;
use McoreServices\TeamleaderSDK\Exceptions\ConfigurationException;
use McoreServices\TeamleaderSDK\Webhooks\WebhookUrls;
use Throwable;

/**
 * The webhooks registered on Teamleader, per connection, and whose they are:
 * this connection's current URL, an old URL of this application, or
 * something else's.
 */
class WebhooksListCommand extends Command
{
    protected $signature = 'teamleader:webhooks:list
                            {--connection=* : These connections (repeatable); default: the default connection}
                            {--all : Every connected connection}
                            {--json : Output as JSON}';

    protected $description = 'List the webhooks registered on Teamleader, per connection';

    public function handle(ConnectionManager $manager): int
    {
        $names = $this->connections($manager);

        if ($names === null) {
            $this->error($manager->missingDefaultMessage());

            return self::FAILURE;
        }

        try {
            $base = WebhookUrls::base();
        } catch (ConfigurationException) {
            $base = null;
        }

        $rows = [];
        $failures = 0;

        foreach ($names as $name) {
            try {
                $expected = $base === null ? null : WebhookUrls::for($name);
                $found = false;

                foreach ($manager->connection($name)->webhooks()->list()['data'] ?? [] as $hook) {
                    $url = is_string($hook['url'] ?? null) ? $hook['url'] : '';
                    $types = array_values(array_filter((array) ($hook['types'] ?? []), 'is_string'));
                    $found = $found || $url === $expected;

                    $rows[] = [
                        'connection' => $name,
                        'url' => $url,
                        'owner' => $this->owner($url, $name, $expected, $base),
                        'types' => $types,
                    ];
                }

                if ($expected !== null && ! $found) {
                    $rows[] = ['connection' => $name, 'url' => $expected, 'owner' => 'not registered', 'types' => []];
                }
            } catch (Throwable $e) {
                $failures++;
                $rows[] = ['connection' => $name, 'url' => '—', 'owner' => 'failed: '.$e->getMessage(), 'types' => []];
            }
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } elseif ($rows === []) {
            $this->line('No webhooks registered.');
        } else {
            $this->table(['Connection', 'URL', 'Whose', 'Types'], array_map(fn (array $row) => [
                $row['connection'],
                $row['url'],
                $row['owner'],
                $row['types'] === [] ? '—' : implode("\n", $row['types']),
            ], $rows));
        }

        if ($base === null && ! $this->option('json')) {
            $this->line('<comment>The webhook route is not registered, so this application\'s URLs cannot be recognised. Add Route::teamleaderWebhooks().</comment>');
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function owner(string $url, string $connection, ?string $expected, ?string $base): string
    {
        if ($url === $expected) {
            return 'this connection';
        }

        $owner = $base === null ? null : WebhookUrls::connectionIn($url, $base);

        return match (true) {
            $owner === null => 'not this application',
            $owner === $connection => 'old URL of this connection',
            default => "this application, connection '{$owner}'",
        };
    }

    /** @return list<string>|null Null when the default connection is wanted but does not exist */
    private function connections(ConnectionManager $manager): ?array
    {
        if ($this->option('all')) {
            return array_keys(array_filter(
                $manager->statuses(),
                fn (array $status) => $status['status'] === ConnectionManager::STATUS_CONNECTED,
            ));
        }

        $given = array_values(array_filter((array) $this->option('connection'), fn ($name) => is_string($name) && $name !== ''));

        if ($given !== []) {
            return $given;
        }

        return $manager->hasDefaultConnection() ? [$manager->getDefaultConnection()] : null;
    }
}
