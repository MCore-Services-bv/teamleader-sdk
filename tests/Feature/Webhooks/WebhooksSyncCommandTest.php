<?php

declare(strict_types=1);

namespace McoreServices\TeamleaderSDK\Tests\Feature\Webhooks;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\PendingCommand;
use McoreServices\TeamleaderSDK\Facades\Teamleader;
use McoreServices\TeamleaderSDK\Tests\TestCase;
use McoreServices\TeamleaderSDK\Webhooks\Events\DealWon;
use McoreServices\TeamleaderSDK\Webhooks\Events\InvoiceBooked;
use McoreServices\TeamleaderSDK\Webhooks\WebhookUrls;
use PHPUnit\Framework\Attributes\Group;

/**
 * v3.8 (§D): teamleader:webhooks:sync and teamleader:webhooks:list — the
 * registered webhooks follow the configuration, on each connection, and only
 * this application's URLs are ever changed.
 */
#[Group('webhooks')]
final class WebhooksSyncCommandTest extends TestCase
{
    private const BASE = 'https://app.test/webhooks/teamleader';

    private const TYPES = ['invoice.booked', 'invoice.paymentRegistered'];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'teamleader.webhooks.url' => self::BASE,
            'teamleader.webhooks.types' => self::TYPES,
        ]);

        Teamleader::fake(['webhooks.list' => ['data' => []]]);
    }

    public function test_it_registers_the_configured_types_on_each_connection(): void
    {
        $this->sync(['brand-a', 'brand-b', 'brand-c'])->assertExitCode(0);

        foreach (['brand-a', 'brand-b', 'brand-c'] as $name) {
            Teamleader::connection($name)->assertSent('webhooks.register', fn (array $body) => $body === [
                'url' => WebhookUrls::for($name),
                'types' => self::TYPES,
            ]);
            Teamleader::connection($name)->assertNotSent('webhooks.unregister');
        }
    }

    public function test_a_second_run_changes_nothing(): void
    {
        foreach (['brand-a', 'brand-b', 'brand-c'] as $name) {
            Teamleader::connection($name)->stub(['webhooks.list' => ['data' => [
                ['url' => WebhookUrls::for($name), 'types' => self::TYPES],
            ]]]);
        }

        $this->sync(['brand-a', 'brand-b', 'brand-c'])
            ->expectsOutputToContain('up to date (2 types)')
            ->assertExitCode(0);

        Teamleader::assertNotSent('webhooks.register');
        Teamleader::assertNotSent('webhooks.unregister');
    }

    public function test_it_adds_missing_types_and_removes_unwanted_ones(): void
    {
        Teamleader::connection('brand-a')->stub(['webhooks.list' => ['data' => [
            ['url' => WebhookUrls::for('brand-a'), 'types' => ['invoice.booked', 'deal.won']],
        ]]]);

        $this->sync(['brand-a'])->assertExitCode(0);

        Teamleader::connection('brand-a')
            ->assertSent('webhooks.register', fn (array $body) => $body['types'] === ['invoice.paymentRegistered'])
            ->assertSent('webhooks.unregister', fn (array $body) => $body === [
                'url' => WebhookUrls::for('brand-a'),
                'types' => ['deal.won'],
            ]);
    }

    public function test_old_urls_of_this_application_are_removed_and_nothing_else(): void
    {
        $old = self::BASE.'/brand-a/'.str_repeat('a', 40);          // before APP_KEY changed
        $renamed = self::BASE.'/brand-old/'.str_repeat('b', 40);    // a connection that no longer exists
        $sibling = WebhookUrls::for('brand-b');                      // another connection on the same account
        $foreign = 'https://zapier.example/hooks/123';                // not this application's

        Teamleader::connection('brand-a')->stub(['webhooks.list' => ['data' => [
            ['url' => $old, 'types' => ['invoice.booked']],
            ['url' => $renamed, 'types' => ['deal.won']],
            ['url' => $sibling, 'types' => ['invoice.booked']],
            ['url' => $foreign, 'types' => ['invoice.booked']],
        ]]]);

        $this->sync(['brand-a', 'brand-b'])->assertExitCode(0);

        Teamleader::connection('brand-a')
            ->assertSent('webhooks.unregister', fn (array $body) => $body === ['url' => $old, 'types' => ['invoice.booked']])
            ->assertSent('webhooks.unregister', fn (array $body) => $body === ['url' => $renamed, 'types' => ['deal.won']])
            ->assertNotSent('webhooks.unregister', fn (array $body) => $body['url'] === $sibling)
            ->assertNotSent('webhooks.unregister', fn (array $body) => $body['url'] === $foreign);
    }

    public function test_a_connection_can_have_its_own_types(): void
    {
        config(['teamleader.webhooks.connections' => ['brand-b' => ['deal.won'], 'brand-c' => []]]);

        Teamleader::connection('brand-c')->stub(['webhooks.list' => ['data' => [
            ['url' => WebhookUrls::for('brand-c'), 'types' => self::TYPES],
        ]]]);

        $this->sync(['brand-a', 'brand-b', 'brand-c'])->assertExitCode(0);

        Teamleader::connection('brand-a')->assertSent('webhooks.register', fn (array $body) => $body['types'] === self::TYPES);
        Teamleader::connection('brand-b')->assertSent('webhooks.register', fn (array $body) => $body['types'] === ['deal.won']);
        Teamleader::connection('brand-c')
            ->assertNotSent('webhooks.register')
            ->assertSent('webhooks.unregister', fn (array $body) => $body['types'] === self::TYPES);
    }

    public function test_dry_run_only_reads(): void
    {
        $this->sync(['brand-a'], ['--dry-run' => true])
            ->expectsOutputToContain('Dry run')
            ->expectsOutputToContain('invoice.booked, invoice.paymentRegistered')
            ->assertExitCode(0);

        Teamleader::assertSent('webhooks.list');
        Teamleader::assertNotSent('webhooks.register');
        Teamleader::assertNotSent('webhooks.unregister');
    }

    public function test_an_unknown_type_stops_before_anything_is_sent(): void
    {
        config(['teamleader.webhooks.connections' => ['brand-b' => ['deal.wonn']]]);

        $this->sync(['brand-a', 'brand-b'])
            ->expectsOutputToContain("Unknown webhook type(s) for 'brand-b': deal.wonn")
            ->assertExitCode(1);

        Teamleader::assertNothingSent();
    }

    public function test_a_url_that_is_not_https_is_refused(): void
    {
        config(['teamleader.webhooks.url' => 'http://localhost/webhooks/teamleader']);

        $this->sync(['brand-a'])
            ->expectsOutputToContain('Teamleader only calls https URLs')
            ->assertExitCode(1);

        Teamleader::assertNothingSent();
    }

    public function test_without_the_route_it_says_how_to_add_it(): void
    {
        config(['teamleader.webhooks.url' => null]);

        $this->sync(['brand-a'])
            ->expectsOutputToContain('Route::teamleaderWebhooks')
            ->assertExitCode(1);
    }

    public function test_a_failing_connection_does_not_stop_the_others(): void
    {
        Teamleader::connection('brand-a')->stub(['webhooks.list' => Teamleader::response()->status(500)->message('Server error')]);

        $this->sync(['brand-a', 'brand-b'])
            ->expectsOutputToContain('brand-a: failed')
            ->assertExitCode(1);

        Teamleader::connection('brand-b')->assertSent('webhooks.register');
    }

    public function test_suggest_lists_the_types_the_listeners_handle(): void
    {
        Event::listen(InvoiceBooked::class, fn () => null);
        Event::listen(DealWon::class, fn () => null);

        $this->artisan('teamleader:webhooks:sync', ['--suggest' => true])
            ->expectsOutputToContain("'deal.won',")
            ->expectsOutputToContain("'invoice.booked',")
            ->expectsOutputToContain('Not in teamleader.webhooks.types yet: deal.won')
            ->assertExitCode(0);

        Teamleader::assertNothingSent();
    }

    public function test_list_shows_whose_each_webhook_is(): void
    {
        Teamleader::connection('brand-a')->stub(['webhooks.list' => ['data' => [
            ['url' => WebhookUrls::for('brand-a'), 'types' => ['invoice.booked']],
            ['url' => self::BASE.'/brand-a/'.str_repeat('a', 40), 'types' => ['deal.won']],
            ['url' => 'https://zapier.example/hooks/123', 'types' => ['deal.won']],
        ]]]);

        // The table is one write, so its rows are read from the JSON output
        $exitCode = Artisan::call('teamleader:webhooks:list', ['--connection' => ['brand-a', 'brand-b'], '--json' => true]);
        $rows = json_decode(Artisan::output(), true);

        $this->assertSame(0, $exitCode);
        $this->assertSame(
            [
                ['brand-a', 'this connection'],
                ['brand-a', 'old URL of this connection'],
                ['brand-a', 'not this application'],
                ['brand-b', 'not registered'],
            ],
            array_map(fn (array $row) => [$row['connection'], $row['owner']], $rows),
        );
        $this->assertSame(WebhookUrls::for('brand-b'), $rows[3]['url']);
    }

    /**
     * @param  list<string>  $connections
     * @param  array<string, mixed>  $options
     */
    private function sync(array $connections, array $options = []): PendingCommand
    {
        return $this->artisan('teamleader:webhooks:sync', ['--connection' => $connections, ...$options]);
    }
}
