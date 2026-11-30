<?php

declare(strict_types=1);

namespace McoreServices\TeamleaderSDK\Webhooks;

use McoreServices\TeamleaderSDK\Connections\ConnectionManager;
use McoreServices\TeamleaderSDK\TeamleaderSDK;

/**
 * A webhook delivery from Teamleader, as a Laravel event.
 *
 * Every delivery fires Events\WebhookReceived, and — when the SDK knows the
 * type — the typed event for it as well (Events\InvoiceBooked,
 * Events\DealWon, …). Both carry the same data:
 *
 *     Event::listen(function (InvoicePaymentRegistered $event) {
 *         $event->connection;   // 'brand-a': the connection whose URL was called
 *         $event->subjectId;    // the invoice's id
 *         $event->sdk()->invoices()->info($event->subjectId);
 *     });
 *
 * Teamleader sends only the type, the account and the subject — never the
 * record — so fetch what you need. The same delivery can arrive more than
 * once and a failed job is retried: make listeners safe to run twice.
 */
abstract readonly class WebhookEvent
{
    /**
     * @param  string  $connection  The connection whose webhook URL was called
     * @param  string  $type  Teamleader's event type, e.g. `invoice.booked`
     * @param  string|null  $subjectType  e.g. `invoice`
     * @param  string|null  $subjectId  The id of the record the event is about
     * @param  string|null  $accountId  The Teamleader account that sent it
     * @param  array<string, mixed>  $payload  The delivery as received
     * @param  int|null  $receiptId  Its row in teamleader_webhook_receipts, when receipts are kept
     */
    public function __construct(
        public string $connection,
        public string $type,
        public ?string $subjectType,
        public ?string $subjectId,
        public ?string $accountId,
        public array $payload,
        public ?int $receiptId = null,
    ) {}

    /**
     * An event from a payload, as the receiver builds it — also for tests:
     *
     *     event(InvoiceBooked::fromPayload('brand-a', ['type' => 'invoice.booked', 'subject' => [...]]));
     *
     * @param  array<string, mixed>  $payload
     */
    public static function fromPayload(string $connection, array $payload, ?int $receiptId = null): static
    {
        $subject = is_array($payload['subject'] ?? null) ? $payload['subject'] : [];
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : [];

        return new static(
            connection: $connection,
            type: is_string($payload['type'] ?? null) ? $payload['type'] : '',
            subjectType: is_string($subject['type'] ?? null) ? $subject['type'] : null,
            subjectId: is_string($subject['id'] ?? null) ? $subject['id'] : null,
            accountId: is_string($account['id'] ?? null) ? $account['id'] : null,
            payload: $payload,
            receiptId: $receiptId,
        );
    }

    /** The SDK of the connection the delivery arrived on */
    public function sdk(): TeamleaderSDK
    {
        return app(ConnectionManager::class)->connection($this->connection);
    }

    /** Whether this is one of the given types, e.g. `is('invoice.booked', 'invoice.sent')` */
    public function is(string ...$types): bool
    {
        return in_array($this->type, $types, true);
    }

    /** The stored delivery, when receipts are kept */
    public function receipt(): ?WebhookReceipt
    {
        return $this->receiptId === null ? null : WebhookReceipt::query()->find($this->receiptId);
    }
}
