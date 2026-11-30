<?php

declare(strict_types=1);

namespace McoreServices\TeamleaderSDK\Tests\Feature\Webhooks;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use McoreServices\TeamleaderSDK\Connections\ConnectionManager;
use McoreServices\TeamleaderSDK\Events\WebhookRefused;
use McoreServices\TeamleaderSDK\Tests\TestCase;
use McoreServices\TeamleaderSDK\Tokens\ArrayTokenStore;
use McoreServices\TeamleaderSDK\Tokens\StoredTokens;
use McoreServices\TeamleaderSDK\Tokens\TokenStore;
use McoreServices\TeamleaderSDK\Webhooks\Events\DealMoved;
use McoreServices\TeamleaderSDK\Webhooks\Events\InvoicePaymentRegistered;
use McoreServices\TeamleaderSDK\Webhooks\Events\WebhookReceived;
use McoreServices\TeamleaderSDK\Webhooks\ProcessWebhook;
use McoreServices\TeamleaderSDK\Webhooks\WebhookReceipt;
use McoreServices\TeamleaderSDK\Webhooks\WebhookUrls;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/**
 * v3.8 (§D): Route::teamleaderWebhooks() — one URL per connection, checked
 * by its token and the payload's account, answered at once, and each
 * delivery fired as WebhookReceived plus its typed event.
 *
 * Payloads have the shape Teamleader sends (checked against 150 real
 * deliveries): type, account and subject — nothing else.
 */
#[Group('webhooks')]
final class WebhookReceiverTest extends TestCase
{
    private const ACCOUNT = 'acce644e-7caa-06bd-8556-15df59531f26';

    private const OTHER_ACCOUNT = '5c7e3a1b-0000-4000-8000-000000000001';

    private const DEAL = '66e9efe4-f641-05f1-b67c-1e6e32337661';

    private const OTHER_DEAL = 'a41109f6-f957-08e3-b07f-91777233695a';

    /** @param  Router  $router */
    protected function defineRoutes($router): void
    {
        $router->teamleaderWebhooks('/webhooks/teamleader');
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['teamleader.connections' => [
            // Connected: the account comes from its stored tokens
            'brand-a' => ['client_id' => 'a-client', 'client_secret' => 'a-secret'],
            // Not connected yet: the account comes from expected_account_id
            'brand-b' => ['client_id' => 'b-client', 'client_secret' => 'b-secret', 'expected_account_id' => self::OTHER_ACCOUNT],
            // Not connected, nothing expected: any account is accepted
            'brand-c' => ['client_id' => 'c-client', 'client_secret' => 'c-secret'],
        ]]);

        $tokens = new ArrayTokenStore;
        $tokens->put('brand-a', new StoredTokens(
            accessToken: 'access',
            refreshToken: 'refresh',
            expiresAt: CarbonImmutable::now()->addHour(),
            accountId: self::ACCOUNT,
        ));

        $this->app->instance(TokenStore::class, $tokens);
        app(ConnectionManager::class)->purge();
    }

    // -- accepted ---------------------------------------------------------------

    public function test_a_delivery_fires_webhook_received_and_the_typed_event(): void
    {
        Event::fake([WebhookReceived::class, DealMoved::class]);

        $this->deliver('brand-a', $this->payload('deal.moved', 'deal', self::DEAL))
            ->assertOk()
            ->assertExactJson(['status' => 'accepted']);

        Event::assertDispatched(DealMoved::class, fn (DealMoved $event) => $event->connection === 'brand-a'
            && $event->type === 'deal.moved'
            && $event->subjectType === 'deal'
            && $event->subjectId === self::DEAL
            && $event->accountId === self::ACCOUNT);
        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event) => $event->subjectId === self::DEAL);
    }

    public function test_webhook_received_fires_before_the_typed_event(): void
    {
        $fired = [];
        Event::listen(WebhookReceived::class, function () use (&$fired) {
            $fired[] = 'received';
        });
        Event::listen(InvoicePaymentRegistered::class, function () use (&$fired) {
            $fired[] = 'typed';
        });

        $this->deliver('brand-a', $this->payload('invoice.paymentRegistered', 'invoice', 'inv-1'))->assertOk();

        $this->assertSame(['received', 'typed'], $fired);
    }

    public function test_a_type_the_sdk_does_not_know_still_arrives_as_webhook_received(): void
    {
        Event::fake([WebhookReceived::class]);

        $this->deliver('brand-a', $this->payload('spaceship.launched', 'spaceship', 'ship-1'))->assertOk();

        Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event) => $event->type === 'spaceship.launched');
    }

    public function test_the_receipt_records_the_delivery_and_its_outcome(): void
    {
        Event::fake([WebhookReceived::class, DealMoved::class]);

        $this->deliver('brand-a', $this->payload('deal.moved', 'deal', self::DEAL))->assertOk();

        $receipt = WebhookReceipt::query()->sole();

        $this->assertSame('brand-a', $receipt->connection);
        $this->assertSame('deal.moved', $receipt->type);
        $this->assertSame('deal', $receipt->subject_type);
        $this->assertSame(self::DEAL, $receipt->subject_id);
        $this->assertSame(self::ACCOUNT, $receipt->account_id);
        $this->assertSame($this->payload('deal.moved', 'deal', self::DEAL), $receipt->payload);
        $this->assertSame(WebhookReceipt::PROCESSED, $receipt->status);
        $this->assertSame(1, $receipt->attempts);
        $this->assertNotNull($receipt->processed_at);
    }

    public function test_the_event_finds_its_receipt_and_its_connection(): void
    {
        $seen = null;
        Event::listen(DealMoved::class, function (DealMoved $event) use (&$seen) {
            $seen = [$event->receipt()?->subject_id, $event->sdk()->connectionName()];
        });

        $this->deliver('brand-a', $this->payload('deal.moved', 'deal', self::DEAL))->assertOk();

        $this->assertSame([self::DEAL, 'brand-a'], $seen);
    }

    public function test_without_receipts_the_delivery_is_still_dispatched(): void
    {
        config(['teamleader.webhooks.receipts.enabled' => false]);
        Event::fake([DealMoved::class]);

        $this->deliver('brand-a', $this->payload('deal.moved', 'deal', self::DEAL))->assertOk();

        Event::assertDispatched(DealMoved::class);
        $this->assertSame(0, WebhookReceipt::query()->count());
    }

    public function test_a_connection_not_connected_yet_is_checked_against_its_expected_account(): void
    {
        Event::fake([DealMoved::class]);

        $this->deliver('brand-b', $this->payload('deal.moved', 'deal', self::DEAL, self::OTHER_ACCOUNT))->assertOk();

        Event::assertDispatched(DealMoved::class, fn (DealMoved $event) => $event->connection === 'brand-b');
    }

    public function test_a_connection_with_no_known_account_accepts_the_delivery(): void
    {
        Event::fake([DealMoved::class]);

        $this->deliver('brand-c', $this->payload('deal.moved', 'deal', self::DEAL, self::OTHER_ACCOUNT))->assertOk();

        Event::assertDispatched(DealMoved::class);
    }

    // -- queue ------------------------------------------------------------------

    public function test_the_job_goes_to_the_configured_queue(): void
    {
        config([
            'teamleader.webhooks.queue' => 'teamleader-webhooks',
            'teamleader.webhooks.queue_connection' => 'database',
        ]);
        Bus::fake();

        $this->deliver('brand-a', $this->payload('deal.moved', 'deal', self::DEAL))->assertOk();

        Bus::assertDispatched(ProcessWebhook::class, fn (ProcessWebhook $job) => $job->queue === 'teamleader-webhooks'
            && $job->connection === 'database'
            && $job->teamleaderConnection === 'brand-a'
            && $job->payload['subject']['id'] === self::DEAL);
    }

    // -- duplicates: merged only while the first is still waiting ---------------

    public function test_an_identical_delivery_is_merged_while_the_first_is_queued(): void
    {
        Bus::fake();

        $this->deliver('brand-a', $this->payload('deal.moved', 'deal', self::DEAL))->assertExactJson(['status' => 'accepted']);
        $this->deliver('brand-a', $this->payload('deal.moved', 'deal', self::DEAL))->assertOk()->assertExactJson(['status' => 'merged']);

        Bus::assertDispatchedTimes(ProcessWebhook::class, 1);
        $this->assertSame(
            [WebhookReceipt::RECEIVED, WebhookReceipt::MERGED],
            WebhookReceipt::query()->orderBy('id')->pluck('status')->all(),
        );
    }

    public function test_another_subject_type_or_connection_is_not_merged(): void
    {
        Bus::fake();

        $this->deliver('brand-a', $this->payload('deal.moved', 'deal', self::DEAL));
        $this->deliver('brand-a', $this->payload('deal.moved', 'deal', self::OTHER_DEAL))->assertExactJson(['status' => 'accepted']);
        $this->deliver('brand-a', $this->payload('deal.updated', 'deal', self::DEAL))->assertExactJson(['status' => 'accepted']);
        $this->deliver('brand-c', $this->payload('deal.moved', 'deal', self::DEAL))->assertExactJson(['status' => 'accepted']);

        Bus::assertDispatchedTimes(ProcessWebhook::class, 4);
    }

    public function test_once_the_job_has_started_an_identical_delivery_queues_again(): void
    {
        // Two real moves of one deal a few minutes apart look exactly alike:
        // the second must not be dropped
        Bus::fake();

        $this->deliver('brand-a', $this->payload('deal.moved', 'deal', self::DEAL));

        Event::fake([WebhookReceived::class, DealMoved::class]);
        Bus::dispatched(ProcessWebhook::class)->first()->handle(app('events'));

        $this->deliver('brand-a', $this->payload('deal.moved', 'deal', self::DEAL))->assertExactJson(['status' => 'accepted']);

        Bus::assertDispatchedTimes(ProcessWebhook::class, 2);
    }

    // -- failures ---------------------------------------------------------------

    public function test_a_listener_that_throws_leaves_the_error_on_the_receipt(): void
    {
        Event::listen(DealMoved::class, function () {
            throw new RuntimeException('CRM is down');
        });

        $receipt = WebhookReceipt::query()->create([
            'connection' => 'brand-a',
            'type' => 'deal.moved',
            'subject_id' => self::DEAL,
            'payload' => $this->payload('deal.moved', 'deal', self::DEAL),
            'status' => WebhookReceipt::RECEIVED,
        ]);
        $job = new ProcessWebhook('brand-a', $this->payload('deal.moved', 'deal', self::DEAL), $receipt->id);

        try {
            $job->handle(app('events'));
            $this->fail('The listener\'s exception was swallowed.');
        } catch (RuntimeException $e) {
            $this->assertSame('CRM is down', $e->getMessage());
        }

        $this->assertSame(WebhookReceipt::PROCESSING, $receipt->refresh()->status);
        $this->assertStringContainsString('CRM is down', (string) $receipt->error);

        $job->failed($e);

        $this->assertSame(WebhookReceipt::FAILED, $receipt->refresh()->status);
    }

    // -- refused: nothing stored, nothing dispatched ----------------------------

    public function test_a_wrong_token_is_a_404(): void
    {
        Event::fake([WebhookRefused::class, WebhookReceived::class]);
        Bus::fake();

        $this->postJson('/webhooks/teamleader/brand-a/'.str_repeat('0', 40), $this->payload('deal.moved', 'deal', self::DEAL))
            ->assertNotFound();

        $this->assertNothingHappened();
        Event::assertDispatched(WebhookRefused::class, fn (WebhookRefused $event) => $event->reason === WebhookRefused::INVALID_TOKEN
            && $event->connection === 'brand-a');
    }

    public function test_another_connections_token_is_a_404(): void
    {
        Event::fake([WebhookRefused::class]);
        Bus::fake();

        $this->postJson('/webhooks/teamleader/brand-a/'.WebhookUrls::token('brand-c'), $this->payload('deal.moved', 'deal', self::DEAL))
            ->assertNotFound();

        $this->assertNothingHappened();
    }

    public function test_a_connection_that_is_not_configured_is_a_404(): void
    {
        Event::fake([WebhookRefused::class]);
        Bus::fake();

        $this->deliver('removed', $this->payload('deal.moved', 'deal', self::DEAL))->assertNotFound();

        $this->assertNothingHappened();
        Event::assertDispatched(WebhookRefused::class, fn (WebhookRefused $event) => $event->reason === WebhookRefused::UNKNOWN_CONNECTION);
    }

    public function test_another_accounts_event_is_refused(): void
    {
        Event::fake([WebhookRefused::class]);
        Bus::fake();

        $this->deliver('brand-a', $this->payload('deal.moved', 'deal', self::DEAL, self::OTHER_ACCOUNT))->assertForbidden();

        $this->assertNothingHappened();
        Event::assertDispatched(WebhookRefused::class, fn (WebhookRefused $event) => $event->reason === WebhookRefused::ACCOUNT_MISMATCH
            && $event->accountId === self::OTHER_ACCOUNT
            && $event->expectedAccountId === self::ACCOUNT);
    }

    public function test_the_expected_account_is_enforced_before_the_first_connection(): void
    {
        Bus::fake();

        $this->deliver('brand-b', $this->payload('deal.moved', 'deal', self::DEAL, self::ACCOUNT))->assertForbidden();

        $this->assertNothingHappened();
    }

    public function test_a_payload_without_an_account_is_refused_when_the_account_is_known(): void
    {
        Bus::fake();

        $this->deliver('brand-a', ['type' => 'deal.moved', 'subject' => ['type' => 'deal', 'id' => self::DEAL]])->assertForbidden();

        $this->assertNothingHappened();
    }

    public function test_a_payload_without_a_type_is_a_422(): void
    {
        Event::fake([WebhookRefused::class]);
        Bus::fake();

        $this->deliver('brand-a', ['subject' => ['type' => 'deal', 'id' => self::DEAL]])->assertUnprocessable();
        $this->call('POST', $this->path('brand-a'), [], [], [], ['CONTENT_TYPE' => 'application/json'], 'not json')->assertUnprocessable();

        $this->assertNothingHappened();
        Event::assertDispatchedTimes(WebhookRefused::class, 2);
    }

    // -- the route --------------------------------------------------------------

    public function test_the_route_is_outside_csrf_protection(): void
    {
        $this->assertContains(ValidateCsrfToken::class, WebhookUrls::route()?->excludedMiddleware() ?? []);
    }

    public function test_a_token_made_with_a_previous_app_key_is_accepted(): void
    {
        $old = config('app.key');
        $oldToken = WebhookUrls::token('brand-a');

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$old]]);
        Event::fake([DealMoved::class]);

        $this->assertNotSame($oldToken, WebhookUrls::token('brand-a'));

        $this->postJson('/webhooks/teamleader/brand-a/'.$oldToken, $this->payload('deal.moved', 'deal', self::DEAL))->assertOk();

        Event::assertDispatched(DealMoved::class);
    }

    // -- helpers ----------------------------------------------------------------

    /** @return array<string, mixed> */
    private function payload(string $type, string $subjectType, string $subjectId, ?string $account = self::ACCOUNT): array
    {
        return [
            'type' => $type,
            'account' => ['id' => $account, 'type' => 'account'],
            'subject' => ['id' => $subjectId, 'type' => $subjectType],
        ];
    }

    private function path(string $connection): string
    {
        return '/webhooks/teamleader/'.$connection.'/'.WebhookUrls::token($connection);
    }

    /** @param  array<string, mixed>  $payload */
    private function deliver(string $connection, array $payload): TestResponse
    {
        return $this->postJson($this->path($connection), $payload);
    }

    private function assertNothingHappened(): void
    {
        Bus::assertNotDispatched(ProcessWebhook::class);
        $this->assertSame(0, WebhookReceipt::query()->count());
    }
}
