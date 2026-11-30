<?php

declare(strict_types=1);

namespace McoreServices\TeamleaderSDK\Webhooks;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Merges a delivery into an identical one that is still waiting in the queue.
 *
 * Teamleader's payload is only type + account + subject: no delivery id and
 * no timestamp, so two real `deal.moved` events for one deal look exactly
 * alike. Merging them for a fixed window would drop the second change. Instead
 * a lock is held from the moment a job is queued until it starts: a delivery
 * that arrives in between is covered by that job (its listeners fetch the
 * current record anyway); one that arrives after it started queues a new job.
 *
 * The lock lives in the cache store `teamleader.webhooks.lock_store` (default:
 * the default store), which must support locks — every Laravel store but
 * `null` does. It expires after `teamleader.webhooks.pending_ttl` seconds, so a
 * job that never runs does not block that subject for good.
 */
final class PendingDeliveries
{
    /**
     * Mark a delivery as queued.
     *
     * @return string|null The lock key to release when the job starts; null when an
     *                     identical delivery is already waiting
     */
    public static function claim(string $connection, string $type, string $subjectId): ?string
    {
        $key = 'teamleader:webhooks:pending:'.sha1($connection.'|'.$type.'|'.$subjectId);

        return self::store()->lock($key, self::ttl())->get() ? $key : null;
    }

    /** The job started (or could not be queued): the next identical delivery queues again */
    public static function release(string $key): void
    {
        self::store()->lock($key)->forceRelease();
    }

    private static function store(): LockProvider
    {
        $name = config('teamleader.webhooks.lock_store');
        $store = Cache::store(is_string($name) && $name !== '' ? $name : null)->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The cache store for Teamleader webhook locks does not support locks. Set TEAMLEADER_WEBHOOKS_LOCK_STORE to one that does (redis, database, file, array).');
        }

        return $store;
    }

    private static function ttl(): int
    {
        return max(1, (int) config('teamleader.webhooks.pending_ttl', 600));
    }
}
