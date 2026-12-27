<?php

namespace App\Support;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Logs every HTTP request slower than `werkbuch.slow_request_ms` with where its time went (WEBU-300): the wait from
 * the server taking the request to the start of PHP, the boot of the app, the queries, the commits and the rest in
 * PHP. Off without the setting; the e2e job of the CI turns it on and shows the lines as warnings of the run.
 */
final class SlowRequests
{
    private float $queryMs = 0.0;

    private int $queries = 0;

    /** @var list<array{sql: string, ms: float}> */
    private array $slowest = [];

    private float $commitMs = 0.0;

    private int $commits = 0;

    /** @var array{at: float, queryMs: float}|null */
    private ?array $committing = null;

    public static function watch(Application $app): void
    {
        $threshold = (int) config('werkbuch.slow_request_ms');
        if ($threshold <= 0) {
            return;
        }

        $tally = new self;
        DB::listen($tally->query(...));
        Event::listen(TransactionCommitting::class, $tally->committing(...));
        Event::listen(TransactionCommitted::class, $tally->committed(...));
        /** @var Kernel $kernel */
        $kernel = $app->make(HttpKernel::class);
        // the kernel counts from its own start: every request comes here, the threshold counts from the server's
        $kernel->whenRequestLifecycleIsLongerThan(-1, fn (Carbon $startedAt, Request $request, Response $response) => $tally->end($startedAt, $request, $response, $threshold));
    }

    private function query(QueryExecuted $query): void
    {
        $ms = (float) $query->time;
        $this->queryMs += $ms;
        $this->queries++;
        $this->slowest[] = ['sql' => Str::limit($query->sql, 200), 'ms' => $ms];
        usort($this->slowest, fn (array $a, array $b) => $b['ms'] <=> $a['ms']);
        $this->slowest = array_slice($this->slowest, 0, 3);
    }

    private function committing(): void
    {
        $this->committing = ['at' => microtime(true), 'queryMs' => $this->queryMs];
    }

    // the outermost commit only (`committing` comes for it alone); with the after-commit callbacks, without their queries
    private function committed(): void
    {
        if ($this->committing === null) {
            return;
        }

        $this->commitMs += (microtime(true) - $this->committing['at']) * 1000 - ($this->queryMs - $this->committing['queryMs']);
        $this->commits++;
        $this->committing = null;
    }

    private function end(Carbon $startedAt, Request $request, Response $response, int $threshold): void
    {
        $end = microtime(true);
        $kernel = (float) $startedAt->format('U.u');
        $received = (float) $request->server('REQUEST_TIME_FLOAT', $kernel);
        // public/index.php defines it; a test request has none
        $script = defined('LARAVEL_START') ? (float) constant('LARAVEL_START') : $kernel;
        $total = ($end - $received) * 1000;

        if ($total > $threshold) {
            Log::warning('Slow request', [
                'method' => $request->method(),
                'path' => $request->path(),
                'status' => $response->getStatusCode(),
                'total_ms' => (int) round($total),
                'before_php_ms' => (int) round(($script - $received) * 1000),
                'boot_ms' => (int) round(($kernel - $script) * 1000),
                'query_ms' => (int) round($this->queryMs),
                'queries' => $this->queries,
                'commit_ms' => (int) round($this->commitMs),
                'commits' => $this->commits,
                'php_ms' => (int) round(($end - $kernel) * 1000 - $this->queryMs - $this->commitMs),
                'slowest' => $this->slowest,
            ]);
        }

        $this->queryMs = $this->commitMs = 0.0;
        $this->queries = $this->commits = 0;
        $this->slowest = [];
        $this->committing = null;
    }
}
