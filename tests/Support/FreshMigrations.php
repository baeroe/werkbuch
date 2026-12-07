<?php

namespace Tests\Support;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

/**
 * DatabaseMigrations without the rollback of every migration after the test: the next test starts with migrate:fresh,
 * and the migrations of 0.6.0 have no way back (WEBU-158). MigrationsRollbackTest rolls back what can go back.
 */
trait FreshMigrations
{
    use DatabaseMigrations;

    public function runDatabaseMigrations(): void
    {
        $this->beforeRefreshingDatabase();
        $this->refreshTestDatabase();
        $this->afterRefreshingDatabase();

        $this->beforeApplicationDestroyed(function (): void {
            RefreshDatabaseState::$migrated = false;
        });
    }
}
