<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PDO;
use Pdo\Mysql;
use Tests\Support\KnowsTheDatabase;
use Tests\TestCase;

/** A change waits its turn in a workbook; on MariaDB it would wait 50 seconds before the person hears that the sheet is busy. */
class MariaDbConnectionConfigTest extends TestCase
{
    use KnowsTheDatabase;

    public function test_a_change_waits_ten_seconds_for_its_turn_at_most(): void
    {
        $command = PHP_VERSION_ID >= 80500 ? Mysql::ATTR_INIT_COMMAND : PDO::MYSQL_ATTR_INIT_COMMAND;

        $this->assertSame('set session innodb_lock_wait_timeout = 10', config('database.connections.mysql.options')[$command]);
    }

    public function test_the_database_keeps_to_it_with_the_other_settings_of_the_connection(): void
    {
        if ($this->onSqlite()) {
            $this->markTestSkipped('Only MariaDB has these settings.');
        }

        $set = DB::selectOne('select @@session.innodb_lock_wait_timeout as turn_wait, @@session.time_zone as clock_zone, @@session.tx_isolation as isolation, @@session.sql_mode as rules');

        $this->assertSame([10, '+00:00', 'READ-COMMITTED'], [(int) $set->turn_wait, $set->clock_zone, $set->isolation]);
        $this->assertStringContainsString('STRICT_TRANS_TABLES', $set->rules);
    }
}
