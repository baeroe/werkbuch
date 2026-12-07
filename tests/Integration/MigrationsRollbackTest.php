<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * Every migration rolls back, newest first, down to the newest one without a way back, which says so (WEBU-158); then the
 * database migrates again.
 */

it('rolls back every migration down to the newest one without a way back, and migrates again', function () {
    $rolledBack = 0;
    while (DB::table('migrations')->count() > 0) {
        try {
            Artisan::call('migrate:rollback', ['--step' => 1]);
        } catch (RuntimeException $stop) {
            expect($stop->getMessage())->toContain('has no way back');
            break;
        }
        $rolledBack++;
    }

    expect($rolledBack)->toBeGreaterThan(0);
    $this->artisan('migrate')->assertSuccessful();
});
