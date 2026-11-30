<?php

declare(strict_types=1);

namespace McoreServices\TeamleaderSDK\Webhooks\Events;

use McoreServices\TeamleaderSDK\Webhooks\WebhookEvent;

/**
 * Every webhook delivery, whatever its type — also a type the SDK does not
 * know yet. The typed event (InvoiceBooked, DealWon, …) fires after it.
 *
 * Listen to this for something that applies to every delivery (an audit, a
 * cache to forget); listen to the typed event for one type.
 */
final readonly class WebhookReceived extends WebhookEvent {}
