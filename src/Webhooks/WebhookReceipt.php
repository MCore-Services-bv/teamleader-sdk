<?php

declare(strict_types=1);

namespace McoreServices\TeamleaderSDK\Webhooks;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One webhook delivery, as it arrived — an audit of what Teamleader sent and
 * what became of it. Kept for `teamleader.webhooks.receipts.keep_days`, then
 * removed by `teamleader:webhooks:prune` (scheduled daily).
 *
 * @property int $id
 * @property string $connection
 * @property string $type
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property string|null $account_id
 * @property array<string, mixed> $payload
 * @property string $status received, merged, processing, processed or failed
 * @property int $attempts
 * @property string|null $error
 * @property Carbon|null $processed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class WebhookReceipt extends Model
{
    /** Stored, the job is queued */
    public const RECEIVED = 'received';

    /** The same type and subject was still waiting in the queue; that job covers this one */
    public const MERGED = 'merged';

    public const PROCESSING = 'processing';

    /** The events fired and every listener returned */
    public const PROCESSED = 'processed';

    /** A listener threw on the last attempt */
    public const FAILED = 'failed';

    protected $table = 'teamleader_webhook_receipts';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'processed_at' => 'datetime',
        ];
    }

    /** @param  Builder<self>  $query */
    public function scopeForConnection(Builder $query, string $connection): void
    {
        $query->where('connection', $connection);
    }

    /** @param  Builder<self>  $query */
    public function scopeForSubject(Builder $query, string $subjectId): void
    {
        $query->where('subject_id', $subjectId);
    }
}
