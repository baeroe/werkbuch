<?php

namespace Tests;

use App\Models\Organization;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Symfony\Component\Uid\Ulid;
use Tests\Support\OpenApi\Contract;
use Tests\Support\OpenApi\RecordContract;

abstract class TestCase extends BaseTestCase
{
    /** How far TEST_CLOCK moves the clock, in microseconds; null without it. */
    private ?int $clockOffset = null;

    private static ?CarbonImmutable $clockStart = null;

    private static ?int $ulidOffset = null;

    /**
     * The event consumers are off from the start of the app, so also while the migrations of a test run and record
     * events (K2); a test switches them on with consumers().
     */
    public function createApplication(): Application
    {
        // DDEV sets WEBHOOKS_ALLOW_PRIVATE=true for the e2e receiver (A373); phpunit.xml forces it off in $_ENV and
        // putenv, but Laravel reads $_SERVER first, where the real environment of the container stays
        // (a test that sets it itself, ConfigTest::setEnv, sets $_ENV too)
        $_SERVER['WEBHOOKS_ALLOW_PRIVATE'] = ($_ENV['WEBHOOKS_ALLOW_PRIVATE'] ?? '') === 'true' ? 'true' : 'false';

        // the same for the limits of the API that DDEV raises for e2e (K9) and of MCP: the tests run with those of phpunit.xml
        $_SERVER['API_RATE_LIMIT'] = $_ENV['API_RATE_LIMIT'] ?? '600';
        $_SERVER['API_SESSION_RATE_LIMIT'] = $_ENV['API_SESSION_RATE_LIMIT'] ?? '3000';
        $_SERVER['MCP_RATE_LIMIT'] = $_ENV['MCP_RATE_LIMIT'] ?? '300';

        // DDEV points the browser at Reverb's port 6001 (REVERB_PUBLIC_PORT); the tests take the port of APP_URL
        $_SERVER['REVERB_PUBLIC_PORT'] = $_ENV['REVERB_PUBLIC_PORT'] ?? '';

        $app = parent::createApplication();
        $app['config']->set('werkbuch.event_consumers', []);

        return $app;
    }

    protected function setUp(): void
    {
        // TEST_CLOCK="23:59 Europe/Berlin" (time, optionally a zone, else UTC): the clock of each test starts today at
        // that time and runs on, so a test that hangs on the day fails at any hour (WEBU-324, the job `pest-midnight`)
        $clock = getenv('TEST_CLOCK');
        if (is_string($clock) && $clock !== '') {
            [$time, $zone] = explode(' ', $clock, 2) + [1 => 'UTC'];
            // the day of the first test of the process: a shard that runs over midnight stays on it, as its ULIDs do
            self::$clockStart ??= CarbonImmutable::parse("today {$time}", $zone);
            $offset = (int) CarbonImmutable::now()->diffInMicroseconds(self::$clockStart);
            $this->clockOffset = $offset;
            // ULIDs are of the moment as in production (the ids of events bound the replay of the search), with the
            // offset of the first test of the process: they keep rising from one test to the next
            $ulids = self::$ulidOffset ??= $offset;
            Str::createUlidsUsing(fn () => new Ulid(Ulid::generate(CarbonImmutable::createFromTimestamp(microtime(true) + $ulids / 1_000_000))));
            $this->runTestClock();
        }

        parent::setUp();

        // the migrations of the first test of a process read the organization (events, locale) before later ones add
        // its columns: the scoped instance would keep that row without them for the whole test
        $this->app->forgetInstance(Organization::class);
        $this->withoutVite();

        // every answer under /api/v1 is checked against the OpenAPI document after the test (A385, K3)
        Contract::reset();
        $kernel = $this->app->make(Kernel::class);
        assert($kernel instanceof HttpKernel);
        $kernel->prependMiddleware(RecordContract::class);
    }

    /** Back from a travel to the clock of TEST_CLOCK, not to the real one. */
    public function travelBack()
    {
        $now = parent::travelBack();
        $this->runTestClock();

        return $now;
    }

    private function runTestClock(): void
    {
        if ($this->clockOffset !== null) {
            $offset = $this->clockOffset;
            // from microtime, not the real now Carbon passes (for now($zone) it reads the UTC time as one of that zone),
            // and no Carbon inside: it would ask this closure again
            Carbon::setTestNow(fn () => new DateTimeImmutable('@'.sprintf('%.6F', microtime(true) + $offset / 1_000_000)));
        }
    }

    protected function tearDown(): void
    {
        try {
            // before the app goes: the first check of a process generates the document
            Contract::assertClean();
        } finally {
            parent::tearDown();
            // TrustHosts sets the host patterns on Symfony's Request statically, for every later test of the process: a
            // request as `production` (ApiDocsRoutesTest) left the host of APP_URL, and a test that came next without
            // ProblemTest in between, as in a Pest shard, got 400 for http://localhost (WEBU-46)
            Request::setTrustedHosts([]);
        }
    }
}
