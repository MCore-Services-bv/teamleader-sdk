<?php

declare(strict_types=1);

namespace McoreServices\TeamleaderSDK\Events;

/**
 * A request to the webhook route was refused: nothing was stored or
 * dispatched. Also logged as a warning.
 *
 * Reasons: `invalid_token` (404), `unknown_connection` (404),
 * `invalid_payload` (422) and `account_mismatch` (403) — a valid URL called
 * with another Teamleader account's event, which is worth looking into.
 */
final readonly class WebhookRefused
{
    public const INVALID_TOKEN = 'invalid_token';

    public const UNKNOWN_CONNECTION = 'unknown_connection';

    public const INVALID_PAYLOAD = 'invalid_payload';

    public const ACCOUNT_MISMATCH = 'account_mismatch';

    public function __construct(
        public string $connection,
        public string $reason,
        public ?string $ip,
        public ?string $type = null,
        public ?string $accountId = null,
        public ?string $expectedAccountId = null,
    ) {}
}
