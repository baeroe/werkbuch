<?php

use App\Support\SlowRequests;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/*
 * SlowRequests logs a request slower than SLOW_REQUEST_MS with where its time went (WEBU-300). The threshold counts
 * from the moment the server took the request (REQUEST_TIME_FLOAT), so a test request that the server took two
 * seconds ago is slow without waiting. The feature tests run in a transaction, where no commit of the outermost level
 * happens: the probe sends the two events of one itself.
 */

/** A route with two queries and one commit; answers the request as if the server had taken it $ago seconds before. */
$probe = function (float $ago) {
    Route::get('/slow-probe', function () {
        DB::select('select 1');
        event(new TransactionCommitting(DB::connection()));
        DB::select('select 2');
        event(new TransactionCommitted(DB::connection()));
        // a nested commit: `committed` without `committing`, counts nothing
        event(new TransactionCommitted(DB::connection()));

        return 'ok';
    });

    return test()->call('GET', '/slow-probe', server: ['REQUEST_TIME_FLOAT' => microtime(true) - $ago]);
};

it('logs a slow request with the time of its queries, its commits and PHP', function () use ($probe) {
    config(['werkbuch.slow_request_ms' => 1000]);
    SlowRequests::watch(app());
    Log::spy();

    $probe(2)->assertOk();

    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context): bool {
        expect($message)->toBe('Slow request')
            ->and($context)->toMatchArray(['method' => 'GET', 'path' => 'slow-probe', 'status' => 200, 'queries' => 2, 'commits' => 1])
            ->and($context['total_ms'])->toBeGreaterThanOrEqual(2000)
            // the two seconds lay before the kernel started, not in the app
            ->and($context['before_php_ms'] + $context['boot_ms'])->toBeGreaterThanOrEqual(1000)
            ->and($context['php_ms'])->toBeLessThan(1000)
            ->and(array_column($context['slowest'], 'sql'))->toEqualCanonicalizing(['select 1', 'select 2']);

        return true;
    });
});

it('logs nothing for a fast request and counts each request on its own', function () use ($probe) {
    config(['werkbuch.slow_request_ms' => 1000]);
    SlowRequests::watch(app());
    Log::spy();

    $probe(2)->assertOk();
    $probe(0)->assertOk();
    $probe(2)->assertOk();

    Log::shouldHaveReceived('warning')->twice()->withArgs(fn (string $message, array $context): bool => $message === 'Slow request' && $context['queries'] === 2 && $context['commits'] === 1);
});

it('logs nothing without the setting', function () use ($probe) {
    Log::spy();

    $probe(2)->assertOk();

    Log::shouldNotHaveReceived('warning');
});
