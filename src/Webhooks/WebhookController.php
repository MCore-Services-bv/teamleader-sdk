<?php

declare(strict_types=1);

namespace McoreServices\TeamleaderSDK\Webhooks;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use McoreServices\TeamleaderSDK\Connections\ConnectionManager;
use McoreServices\TeamleaderSDK\Events\WebhookRefused;
use McoreServices\TeamleaderSDK\Tokens\DatabaseTokenStore;
use McoreServices\TeamleaderSDK\Tokens\TokenStore;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * POST {route}/{connection}/{token} — Route::teamleaderWebhooks().
 *
 * Checks, in order: the token belongs to the connection (404), the connection
 * is configured (404), the payload has a type (422), and the payload's
 * account is the connection's account (403). Then stores a receipt, queues
 * ProcessWebhook and answers 200 — within milliseconds, so Teamleader never
 * times out. A refused request stores and dispatches nothing.
 */
final class WebhookController
{
    public function __invoke(Request $request, ConnectionManager $manager, string $connection, string $token): JsonResponse
    {
        if (! WebhookUrls::verify($connection, $token)) {
            return $this->refuse($request, $connection, WebhookRefused::INVALID_TOKEN, 404);
        }

        if (! $manager->isConfigured($connection)) {
            return $this->refuse($request, $connection, WebhookRefused::UNKNOWN_CONNECTION, 404);
        }

        $payload = $this->payload($request);
        $type = is_string($payload['type'] ?? null) ? $payload['type'] : '';

        if ($payload === null || $type === '') {
            return $this->refuse($request, $connection, WebhookRefused::INVALID_PAYLOAD, 422);
        }

        $event = Events\WebhookReceived::fromPayload($connection, $payload);
        $expected = $this->accountOf($manager, $connection);

        // Teamleader sends account.id on every delivery; a URL that leaked to
        // another account, or a forged call with a valid URL, is refused
        if ($expected !== null && $event->accountId !== $expected) {
            return $this->refuse($request, $connection, WebhookRefused::ACCOUNT_MISMATCH, 403, $type, $event->accountId, $expected);
        }

        $receipt = $this->store($event);
        $pendingKey = null;

        if ($event->subjectId !== null) {
            $pendingKey = PendingDeliveries::claim($connection, $type, $event->subjectId);

            if ($pendingKey === null) {
                $receipt?->update(['status' => WebhookReceipt::MERGED, 'processed_at' => now()]);

                return new JsonResponse(['status' => 'merged']);
            }
        }

        try {
            $job = new ProcessWebhook($connection, $payload, $receipt?->id, $pendingKey);

            app(Dispatcher::class)->dispatch($job
                ->onConnection($this->configured('teamleader.webhooks.queue_connection'))
                ->onQueue($this->configured('teamleader.webhooks.queue')));
        } catch (Throwable $e) {
            if ($pendingKey !== null) {
                PendingDeliveries::release($pendingKey);
            }

            $receipt?->update(['status' => WebhookReceipt::FAILED, 'error' => mb_substr($e::class.': '.$e->getMessage(), 0, 2000)]);

            throw $e;
        }

        return new JsonResponse(['status' => 'accepted']);
    }

    /** @return array<string, mixed>|null */
    private function payload(Request $request): ?array
    {
        $decoded = json_decode($request->getContent(), true);

        if (is_array($decoded)) {
            return $decoded;
        }

        $form = $request->request->all();

        return $form !== [] ? $form : null;
    }

    /** The account the connection is connected to; the expected one before the first authorization */
    private function accountOf(ConnectionManager $manager, string $connection): ?string
    {
        // Read from the token store, not through the SDK: building the SDK can
        // refresh an expired token, which has no place in a webhook request
        try {
            $stored = (app()->bound(TokenStore::class) ? app(TokenStore::class) : new DatabaseTokenStore)
                ->get($connection)?->accountId;
        } catch (Throwable) {
            $stored = null;
        }

        if (is_string($stored) && $stored !== '') {
            return $stored;
        }

        try {
            return $manager->config($connection)->expectedAccountId;
        } catch (Throwable) {
            return null;
        }
    }

    private function store(WebhookEvent $event): ?WebhookReceipt
    {
        if (! config('teamleader.webhooks.receipts.enabled', true)) {
            return null;
        }

        try {
            return WebhookReceipt::query()->create([
                'connection' => $event->connection,
                'type' => mb_substr($event->type, 0, 100),
                'subject_type' => $event->subjectType === null ? null : mb_substr($event->subjectType, 0, 50),
                'subject_id' => $event->subjectId === null ? null : mb_substr($event->subjectId, 0, 64),
                'account_id' => $event->accountId === null ? null : mb_substr($event->accountId, 0, 64),
                'payload' => $event->payload,
                'status' => WebhookReceipt::RECEIVED,
            ]);
        } catch (Throwable $e) {
            // A missing table must not lose the delivery: log, and go on without a receipt
            $this->logger()->error('Teamleader webhook receipt could not be stored; run `php artisan migrate`, or set teamleader.webhooks.receipts.enabled to false.', [
                'connection' => $event->connection,
                'type' => $event->type,
                'exception' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function refuse(
        Request $request,
        string $connection,
        string $reason,
        int $status,
        ?string $type = null,
        ?string $accountId = null,
        ?string $expected = null,
    ): JsonResponse {
        $this->logger()->warning('Teamleader webhook refused: '.$reason, array_filter([
            'connection' => $connection,
            'reason' => $reason,
            'ip' => $request->ip(),
            'type' => $type,
            'account_id' => $accountId,
            'expected_account_id' => $expected,
        ], fn ($value) => $value !== null));

        event(new WebhookRefused($connection, $reason, $request->ip(), $type, $accountId, $expected));

        return new JsonResponse(['status' => 'refused'], $status);
    }

    private function configured(string $key): ?string
    {
        $value = config($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function logger(): LoggerInterface
    {
        $channel = config('teamleader.logging.channel');

        return app('log')->channel(is_string($channel) && $channel !== '' ? $channel : null);
    }
}
