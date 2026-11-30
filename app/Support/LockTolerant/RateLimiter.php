<?php

namespace App\Support\LockTolerant;

use App\Services\WriteLock;
use Illuminate\Cache\RateLimiter as BaseRateLimiter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use PDOException;

/**
 * EA-10 (P-11). The rate limiter counts hits in the cache, which on the host is the same SQLite file as the data.
 * When saves queue for that file's single write lock past the busy timeout, counting a hit threw "database is
 * locked" and the request failed with a 500 before it started. A hit that cannot be counted now lets the request
 * through: the limit is a guard against floods, and a missed count under contention is the lesser harm. Reads are
 * never blocked in WAL mode, so an already-reached limit still refuses.
 */
class RateLimiter extends BaseRateLimiter
{
    public function increment($key, $decaySeconds = 60, $amount = 1)
    {
        try {
            return parent::increment($key, $decaySeconds, $amount);
        } catch (QueryException|PDOException $e) {
            if (! WriteLock::isTimeout($e)) {
                throw $e;
            }
            Log::warning('Rate limiter hit not counted: the database was busy.');

            return 0;
        }
    }
}
