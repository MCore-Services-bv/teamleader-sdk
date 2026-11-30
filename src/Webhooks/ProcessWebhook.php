<?php

declare(strict_types=1);

namespace McoreServices\TeamleaderSDK\Webhooks;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Fires the events for one webhook delivery: WebhookReceived, then the typed
 * event. Queued by the webhook route, so Teamleader gets its answer at once
 * and the listeners run on a worker.
 *
 * Queue: `teamleader.webhooks.queue` on `teamleader.webhooks.queue_connection`
 * (defaults: the application's). Tried three times; listeners must be safe to
 * run again.
 */
final class ProcessWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    /**
     * @param  string  $teamleaderConnection  The connection the delivery arrived on
     *                                        (`$connection` is the queue connection)
     * @param  array<string, mixed>  $payload  The delivery as received
     * @param  int|null  $receiptId  Its receipt, when receipts are kept
     * @param  string|null  $pendingKey  The PendingDeliveries lock to release on start
     */
    public function __construct(
        public string $teamleaderConnection,
        public array $payload,
        public ?int $receiptId = null,
        public ?string $pendingKey = null,
    ) {}

    public function handle(Dispatcher $events): void
    {
        // From here on, the same type and subject queues a new job: what
        // changes now may not be seen by the listeners below
        if ($this->pendingKey !== null) {
            PendingDeliveries::release($this->pendingKey);
        }

        $this->updateReceipt(['status' => WebhookReceipt::PROCESSING, 'attempts' => $this->attempts()]);

        try {
            foreach (EventMap::eventsFor($this->teamleaderConnection, $this->payload, $this->receiptId) as $event) {
                $events->dispatch($event);
            }
        } catch (Throwable $e) {
            $this->updateReceipt(['error' => $this->describe($e)]);

            throw $e;
        }

        $this->updateReceipt(['status' => WebhookReceipt::PROCESSED, 'processed_at' => now(), 'error' => null]);
    }

    /** The last attempt failed */
    public function failed(?Throwable $e): void
    {
        $this->updateReceipt(['status' => WebhookReceipt::FAILED, 'error' => $e ? $this->describe($e) : null]);
    }

    /** @return list<string> */
    public function tags(): array
    {
        return ['teamleader', 'teamleader-webhook', 'connection:'.$this->teamleaderConnection, 'type:'.($this->payload['type'] ?? 'unknown')];
    }

    /** @param  array<string, mixed>  $attributes */
    private function updateReceipt(array $attributes): void
    {
        if ($this->receiptId === null) {
            return;
        }

        try {
            WebhookReceipt::query()->whereKey($this->receiptId)->update($attributes);
        } catch (Throwable) {
            // The audit never stops the listeners
        }
    }

    private function describe(Throwable $e): string
    {
        return mb_substr($e::class.': '.$e->getMessage(), 0, 2000);
    }
}
