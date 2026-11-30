<?php

declare(strict_types=1);

namespace McoreServices\TeamleaderSDK\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use McoreServices\TeamleaderSDK\Webhooks\WebhookReceipt;

/**
 * Remove webhook receipts older than teamleader.webhooks.receipts.keep_days.
 * Scheduled daily by the package in an application with the webhook route.
 */
class WebhooksPruneCommand extends Command
{
    protected $signature = 'teamleader:webhooks:prune
                            {--days= : Keep this many days instead of teamleader.webhooks.receipts.keep_days}';

    protected $description = 'Remove old Teamleader webhook receipts';

    public function handle(): int
    {
        $option = $this->option('days');
        $days = $option !== null ? (int) $option : (int) config('teamleader.webhooks.receipts.keep_days', 30);

        if ($days <= 0) {
            $this->line('Webhook receipts are kept for good (keep_days is 0).');

            return self::SUCCESS;
        }

        $model = new WebhookReceipt;

        if (! Schema::connection($model->getConnectionName())->hasTable($model->getTable())) {
            $this->line('No webhook receipts table; nothing to prune.');

            return self::SUCCESS;
        }

        $deleted = WebhookReceipt::query()->where('created_at', '<', now()->subDays($days))->delete();

        $this->line("{$deleted} webhook receipt(s) older than {$days} days removed.");

        return self::SUCCESS;
    }
}
