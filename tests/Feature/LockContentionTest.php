<?php

namespace Tests\Feature;

use App\Support\LockTolerant\DatabaseSessionHandler;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use Tests\TestCase;

/**
 * EA-10 (P-11): with the database's single write lock held by someone else past the busy timeout, the session save
 * and the rate limiter's hit no longer throw (a 500 for a change that was saved); anything else still does.
 */
class LockContentionTest extends TestCase
{
    private string $file;

    private PDO $holder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = tempnam(sys_get_temp_dir(), 'locktest').'.sqlite';
        touch($this->file);
        config(['database.connections.locktest' => ['driver' => 'sqlite', 'database' => $this->file, 'prefix' => '', 'busy_timeout' => 50, 'journal_mode' => 'wal', 'foreign_key_constraints' => false]]);
        Schema::connection('locktest')->create('sessions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->foreignId('user_id')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->longText('payload');
            $t->integer('last_activity');
        });
        Schema::connection('locktest')->create('cache', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->integer('expiration');
        });

        // Someone else holds the write lock.
        $this->holder = new PDO('sqlite:'.$this->file);
        $this->holder->exec('BEGIN IMMEDIATE');
    }

    protected function tearDown(): void
    {
        $this->holder->exec('ROLLBACK');
        DB::purge('locktest');
        @unlink($this->file);
        parent::tearDown();
    }

    public function test_a_session_save_the_busy_database_refuses_is_skipped_not_thrown(): void
    {
        $handler = new DatabaseSessionHandler(DB::connection('locktest'), 'sessions', 120, $this->app);

        $this->assertTrue($handler->write('a-session', 'payload'));
        $this->holder->exec('ROLLBACK');
        $this->holder->exec('BEGIN IMMEDIATE');
        $this->assertSame(0, DB::connection('locktest')->table('sessions')->count(), 'Nothing was written while the lock was held.');
    }

    public function test_a_session_save_is_written_once_the_lock_is_free(): void
    {
        $this->holder->exec('ROLLBACK');
        $handler = new DatabaseSessionHandler(DB::connection('locktest'), 'sessions', 120, $this->app);

        $this->assertTrue($handler->write('a-session', 'payload'));
        $this->assertSame(1, DB::connection('locktest')->table('sessions')->count());
        $this->holder->exec('BEGIN IMMEDIATE');
    }

    public function test_a_rate_limiter_hit_the_busy_database_refuses_lets_the_request_through(): void
    {
        config(['cache.stores.locktest' => ['driver' => 'database', 'connection' => 'locktest', 'table' => 'cache', 'lock_connection' => 'locktest']]);
        $limiter = new \App\Support\LockTolerant\RateLimiter(cache()->store('locktest'));

        $this->assertSame(0, $limiter->hit('someone', 60));
        $this->assertFalse($limiter->tooManyAttempts('someone', 1));
    }

    public function test_the_app_uses_the_tolerant_limiter_and_session_handler(): void
    {
        $this->assertInstanceOf(\App\Support\LockTolerant\RateLimiter::class, app(RateLimiter::class));
        config(['session.driver' => 'database']);
        $this->assertInstanceOf(DatabaseSessionHandler::class, app('session')->driver('database')->getHandler());
    }

    public function test_other_database_errors_still_surface(): void
    {
        $handler = new DatabaseSessionHandler(DB::connection('locktest'), 'no_such_table', 120, $this->app);

        $this->expectException(QueryException::class);
        $handler->write('a-session', 'payload');
    }
}
