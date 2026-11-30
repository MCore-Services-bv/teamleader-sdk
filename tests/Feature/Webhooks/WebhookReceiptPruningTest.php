<?php

declare(strict_types=1);

namespace McoreServices\TeamleaderSDK\Tests\Feature\Webhooks;

use DateTimeInterface;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;
use McoreServices\TeamleaderSDK\Tests\TestCase;
use McoreServices\TeamleaderSDK\Webhooks\WebhookReceipt;
use PHPUnit\Framework\Attributes\Group;

/**
 * v3.8 (§D): receipts are an audit, not an archive — removed after
 * keep_days by teamleader:webhooks:prune, which the package schedules daily
 * in an application that registered the webhook route.
 */
#[Group('webhooks')]
final class WebhookReceiptPruningTest extends TestCase
{
    /** @param  Router  $router */
    protected function defineRoutes($router): void
    {
        $router->teamleaderWebhooks('/webhooks/teamleader');
    }

    public function test_receipts_older_than_keep_days_are_removed(): void
    {
        $old = $this->receipt(now()->subDays(31));
        $recent = $this->receipt(now()->subDays(29));

        $this->artisan('teamleader:webhooks:prune')
            ->expectsOutputToContain('1 webhook receipt(s) older than 30 days removed.')
            ->assertExitCode(0);

        $this->assertNull(WebhookReceipt::query()->find($old->id));
        $this->assertNotNull(WebhookReceipt::query()->find($recent->id));
    }

    public function test_days_can_be_given(): void
    {
        $this->receipt(now()->subDays(3));

        $this->artisan('teamleader:webhooks:prune', ['--days' => 2])->assertExitCode(0);

        $this->assertSame(0, WebhookReceipt::query()->count());
    }

    public function test_keep_days_zero_keeps_everything(): void
    {
        config(['teamleader.webhooks.receipts.keep_days' => 0]);
        $this->receipt(now()->subYears(2));

        $this->artisan('teamleader:webhooks:prune')
            ->expectsOutputToContain('kept for good')
            ->assertExitCode(0);

        $this->assertSame(1, WebhookReceipt::query()->count());
    }

    public function test_pruning_is_scheduled_daily_when_the_route_exists(): void
    {
        $this->app->forgetInstance(Schedule::class);

        $this->assertContains('0 0 * * *', $this->scheduled('teamleader:webhooks:prune'));
    }

    public function test_pruning_is_not_scheduled_without_receipts(): void
    {
        config(['teamleader.webhooks.receipts.enabled' => false]);
        $this->app->forgetInstance(Schedule::class);

        $this->assertSame([], $this->scheduled('teamleader:webhooks:prune'));
    }

    /** @return list<string> The cron expressions of the scheduled runs of a command */
    private function scheduled(string $command): array
    {
        $events = array_filter(
            app(Schedule::class)->events(),
            fn (ScheduledEvent $event) => str_contains((string) $event->command, $command),
        );

        return array_values(array_map(fn (ScheduledEvent $event) => $event->expression, $events));
    }

    private function receipt(DateTimeInterface $at): WebhookReceipt
    {
        $receipt = WebhookReceipt::query()->create([
            'connection' => 'brand-a',
            'type' => 'deal.moved',
            'subject_id' => 'deal-1',
            'payload' => ['type' => 'deal.moved'],
            'status' => WebhookReceipt::PROCESSED,
        ]);

        $receipt->forceFill(['created_at' => $at])->save();

        return $receipt;
    }
}
