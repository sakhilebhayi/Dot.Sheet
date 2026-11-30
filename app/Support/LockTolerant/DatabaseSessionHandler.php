<?php

namespace App\Support\LockTolerant;

use App\Services\WriteLock;
use Illuminate\Database\QueryException;
use Illuminate\Session\DatabaseSessionHandler as BaseHandler;
use Illuminate\Support\Facades\Log;
use PDOException;

/**
 * EA-10 (P-11). The session is saved after the response is built, in the same SQLite file as the data. Under heavy
 * saving a session write could wait past the busy timeout and throw, turning a request whose change WAS saved into a
 * 500. The write is tried again briefly; if the database is still busy, this one session save is skipped (logged).
 * The session already in the database stays valid, so the person stays signed in; what is lost is at most this
 * request's own session changes (its last-activity time, or a flash message on a request that was itself busy).
 */
class DatabaseSessionHandler extends BaseHandler
{
    /** Pauses before the retries, in milliseconds: 0.25 s then 0.75 s on top of the connection's busy timeout. */
    private const RETRY_PAUSES_MS = [250, 750];

    public function write($sessionId, $data): bool
    {
        foreach ([...self::RETRY_PAUSES_MS, null] as $pause) {
            try {
                return parent::write($sessionId, $data);
            } catch (QueryException|PDOException $e) {
                if (! WriteLock::isTimeout($e)) {
                    throw $e;
                }
                if ($pause === null) {
                    Log::warning('Session save skipped: the database was busy.');

                    return true;
                }
                usleep($pause * 1000);
            }
        }

        return true;
    }
}
