<?php

declare(strict_types=1);

namespace McoreServices\TeamleaderSDK\Tests\Unit\Webhooks;

use McoreServices\TeamleaderSDK\Resources\Other\Webhooks;
use McoreServices\TeamleaderSDK\Webhooks\EventMap;
use McoreServices\TeamleaderSDK\Webhooks\Events\DealWon;
use McoreServices\TeamleaderSDK\Webhooks\Events\NextgenProjectCreated;
use McoreServices\TeamleaderSDK\Webhooks\Events\WebhookReceived;
use McoreServices\TeamleaderSDK\Webhooks\WebhookEvent;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * v3.8 (§D): one typed event per webhook type. Webhooks::EVENT_TYPES is held
 * to the specification's enum by OtherSpecContractTest, and the events are
 * held to EVENT_TYPES here — so a new type in the specification surfaces as a
 * failing test until `php bin/webhook-events` is run.
 */
#[Group('webhooks')]
final class EventMapTest extends TestCase
{
    public function test_every_webhook_type_has_a_typed_event(): void
    {
        $types = Webhooks::EVENT_TYPES;
        sort($types);

        $this->assertSame($types, array_keys(EventMap::CLASSES));
    }

    public function test_each_event_class_stands_for_its_type(): void
    {
        foreach (EventMap::CLASSES as $type => $class) {
            $this->assertTrue(class_exists($class), "{$class} does not exist.");
            $this->assertTrue(is_subclass_of($class, WebhookEvent::class), "{$class} is not a WebhookEvent.");
            $this->assertTrue((new ReflectionClass($class))->isFinal(), "{$class} is not final.");
            $this->assertSame($type, $class::TYPE);
            $this->assertSame($type, EventMap::typeOf($class));
        }
    }

    public function test_class_names_follow_the_type(): void
    {
        $this->assertSame(DealWon::class, EventMap::classFor('deal.won'));
        $this->assertSame(NextgenProjectCreated::class, EventMap::classFor('nextgenProject.created'));
        $this->assertNull(EventMap::classFor('spaceship.launched'));
        $this->assertNull(EventMap::typeOf(WebhookReceived::class));
    }

    public function test_a_delivery_fires_webhook_received_then_the_typed_event(): void
    {
        $events = EventMap::eventsFor('brand-a', [
            'type' => 'deal.won',
            'account' => ['id' => 'account-1', 'type' => 'account'],
            'subject' => ['id' => 'deal-1', 'type' => 'deal'],
        ], 7);

        $this->assertCount(2, $events);
        $this->assertInstanceOf(WebhookReceived::class, $events[0]);
        $this->assertInstanceOf(DealWon::class, $events[1]);

        foreach ($events as $event) {
            $this->assertSame('brand-a', $event->connection);
            $this->assertSame('deal.won', $event->type);
            $this->assertSame('deal', $event->subjectType);
            $this->assertSame('deal-1', $event->subjectId);
            $this->assertSame('account-1', $event->accountId);
            $this->assertSame(7, $event->receiptId);
            $this->assertTrue($event->is('deal.lost', 'deal.won'));
        }
    }

    public function test_an_unknown_type_fires_only_webhook_received(): void
    {
        $events = EventMap::eventsFor('brand-a', ['type' => 'spaceship.launched']);

        $this->assertCount(1, $events);
        $this->assertInstanceOf(WebhookReceived::class, $events[0]);
        $this->assertNull($events[0]->subjectId);
        $this->assertNull($events[0]->accountId);
    }

    public function test_the_generated_files_are_up_to_date(): void
    {
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../../../bin/webhook-events').' --check 2>&1', $output, $code);

        $this->assertSame(0, $code, implode("\n", $output));
    }
}
