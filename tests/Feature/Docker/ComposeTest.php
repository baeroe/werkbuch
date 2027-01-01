<?php

use App\Actions\Auth\EnsureAdmin;
use App\Support\TrustedRequests;
use Symfony\Component\Process\Process;
use Tests\Support\RepoFiles;

/*
 * The Compose stack (phase 14, task 4a): what docker-compose.yml starts, how the services reach each other and which
 * variables it needs. `docker compose config` and an actual start are checked by hand (task report).
 */

const COMPOSE_BASE_PREFIXES = '/^(PHP_|NGINX_|SSL_|LOG_|APACHE_|HEALTHCHECK_PATH|TRUSTED_PROXY)/';

$compose = fn (): array => RepoFiles::yaml('docker-compose.yml');

/** The default of a `${NAME:-default}` value: the literal for a plain value, null for `${NAME:?…}` (no default). */
$default = function (mixed $value): ?string {
    $value = (string) $value;

    if (preg_match('/^\$\{[A-Z_]+:-(.*)\}$/s', $value, $match) === 1) {
        return $match[1];
    }

    return str_starts_with($value, '${') ? null : $value;
};

$appServices = ['werkbuch', 'reverb', 'queue', 'queue-index', 'queue-webhooks', 'scheduler'];

it('runs the services of spec 8.1 with the workers split like DDEV', function () use ($compose, $appServices) {
    $services = $compose()['services'];

    expect(array_keys($services))->toEqualCanonicalizing([...$appServices, 'mariadb', 'meilisearch', 'gotenberg']);

    foreach ($appServices as $name) {
        expect($services[$name]['image'])->toBe('${WERKBUCH_IMAGE:-baeroe/werkbuch:latest}');
    }
});

it('uses the pinned MariaDB of the CI and the Meilisearch of DDEV and the CI', function () use ($compose) {
    $services = $compose()['services'];
    $ci = RepoFiles::yaml('.github/workflows/tests.yml')['jobs']['pest']['services'];
    $ddev = RepoFiles::yaml('.ddev/docker-compose.meilisearch.yaml')['services']['meilisearch']['image'];

    expect($services['mariadb']['image'])->toBe($ci['mariadb']['image'])
        ->and($services['mariadb']['image'])->toMatch('/^mariadb:\d+\.\d+\.\d+@sha256:[0-9a-f]{64}$/')
        ->and($services['meilisearch']['image'])->toBe($ddev)
        ->and($services['meilisearch']['image'])->toBe($ci['meilisearch']['image'])
        ->and($services['meilisearch']['image'])->toMatch('/@sha256:[0-9a-f]{64}$/');
});

it('starts MariaDB with a packet size like DDEV and root only from inside', function () use ($compose) {
    $mariadb = $compose()['services']['mariadb'];

    expect($mariadb['command'])->toBe(['--max-allowed-packet=64M'])
        ->and($mariadb['environment']['MARIADB_ROOT_HOST'])->toBe('localhost')
        ->and($mariadb['environment']['MARIADB_DATABASE'])->toBe('werkbuch')
        ->and($mariadb['environment']['MARIADB_USER'])->toBe('werkbuch');
});

it('publishes only werkbuch, on 7740 unless WERKBUCH_PORT says otherwise', function () use ($compose) {
    $services = $compose()['services'];

    expect($services['werkbuch']['ports'])->toBe(['${WERKBUCH_BIND:-0.0.0.0}:${WERKBUCH_PORT:-7740}:8080']);

    foreach ($services as $name => $service) {
        if ($name !== 'werkbuch') {
            expect($service)->not->toHaveKey('ports', "{$name} publishes a port");
        }
    }
});

it('keeps MariaDB, Meilisearch and Reverb on the internal network', function () use ($compose, $appServices) {
    $compose = $compose();

    expect($compose['networks']['backend']['internal'])->toBeTrue();

    foreach (['mariadb', 'meilisearch', 'reverb'] as $name) {
        expect($compose['services'][$name]['networks'])->toBe(['backend']);
    }

    foreach (array_diff($appServices, ['reverb']) as $name) {
        expect($compose['services'][$name]['networks'])->toBe(['default', 'backend']);
    }
});

it('mounts the data volume where the app writes, read-only for Reverb', function () use ($compose, $appServices) {
    $services = $compose()['services'];

    foreach (array_diff($appServices, ['reverb']) as $name) {
        expect($services[$name]['volumes'])->toBe(['werkbuch-data:/var/www/html/storage/app']);
    }

    expect($services['reverb']['volumes'])->toBe(['werkbuch-data:/var/www/html/storage/app:ro'])
        ->and($services['mariadb']['volumes'])->toBe(['mariadb-data:/var/lib/mysql'])
        ->and($services['meilisearch']['volumes'])->toBe(['meili-data:/meili_data'])
        ->and(array_keys($compose()['volumes']))->toEqualCanonicalizing(['werkbuch-data', 'mariadb-data', 'meili-data']);
});

it('starts the workers, the scheduler and Reverb only after werkbuch is healthy, werkbuch only after MariaDB and Meilisearch', function () use ($compose) {
    $services = $compose()['services'];

    // Gotenberg only started: a PDF is optional, werkbuch starts without it (WEBU-4)
    expect($services['werkbuch']['depends_on'])->toBe(['mariadb' => ['condition' => 'service_healthy'], 'meilisearch' => ['condition' => 'service_healthy'], 'gotenberg' => ['condition' => 'service_started']]);

    foreach (['reverb', 'queue', 'queue-index', 'queue-webhooks', 'scheduler'] as $name) {
        expect($services[$name]['depends_on'])->toBe(['werkbuch' => ['condition' => 'service_healthy']]);
    }
});

it('checks every service\'s health, werkbuch for the host of APP_URL', function () use ($compose) {
    $services = $compose()['services'];

    foreach ($services as $name => $service) {
        expect($service['healthcheck']['test'] ?? null)->not->toBeNull("{$name} has no healthcheck");
    }

    $web = implode(' ', $services['werkbuch']['healthcheck']['test']);

    expect($web)->toContain('${APP_URL#*://}')
        ->and($web)->toContain('Host: ')
        ->and($web)->toContain('http://localhost:8080/up')
        ->and($services['werkbuch']['healthcheck']['start_period'])->toBe('300s')
        ->and($services['reverb']['healthcheck']['test'])->toContain('http://localhost:6001/up')
        ->and($services['queue']['healthcheck']['test'])->toContain('healthcheck-queue')
        ->and($services['queue-index']['healthcheck']['test'])->toContain('healthcheck-queue')
        ->and($services['queue-webhooks']['healthcheck']['test'])->toContain('healthcheck-queue')
        ->and($services['scheduler']['healthcheck']['test'])->toContain('healthcheck-schedule')
        ->and(implode(' ', $services['meilisearch']['healthcheck']['test']))->toContain('http://localhost:7700/health');
});

// the image writes the random password of its healthcheck user unquoted into .my-healthcheck.cnf; one that starts and
// ends with " is read without its quotes and never matches (WEBU-344). --connect counts Access denied as connected.
it('checks MariaDB without the password of the healthcheck user, in both files and in the CI', function () {
    foreach (['docker-compose.yml', 'docker-compose.standalone.yml'] as $file) {
        expect(RepoFiles::yaml($file)['services']['mariadb']['healthcheck']['test'])->toBe(['CMD', 'healthcheck.sh', '--connect'], $file);
    }

    $ci = RepoFiles::text('.github/workflows/tests.yml');

    expect(substr_count($ci, '--health-cmd="healthcheck.sh --connect"'))->toBe(substr_count($ci, 'image: mariadb:'))
        ->and($ci)->not->toContain('innodb_initialized');
});

it('stops the workers with SIGTERM and gives a job 30 seconds', function () use ($compose) {
    $services = $compose()['services'];

    foreach (['queue', 'queue-index', 'queue-webhooks'] as $name) {
        expect($services[$name]['stop_signal'])->toBe('SIGTERM')
            ->and($services[$name]['stop_grace_period'])->toBe('30s');
    }

    expect($services['scheduler']['stop_signal'])->toBe('SIGTERM')
        ->and($services['reverb']['stop_signal'])->toBe('SIGTERM');
});

it('gives the admin account only to werkbuch', function () use ($compose, $appServices) {
    $services = $compose()['services'];

    foreach (array_diff($appServices, ['werkbuch']) as $name) {
        expect($services[$name]['environment'])->not->toHaveKey('ADMIN_EMAIL')
            ->and($services[$name]['environment'])->not->toHaveKey('ADMIN_PASSWORD');
    }

    expect($services['werkbuch']['environment']['ADMIN_PASSWORD'])->toBe('${ADMIN_PASSWORD:-}')
        ->and($services['werkbuch']['environment']['ADMIN_EMAIL'])->toStartWith('${ADMIN_EMAIL:?');
});

it('ships no usable password: Compose refuses to start without them', function () use ($compose, $default) {
    $services = $compose()['services'];
    $example = RepoFiles::text('.env.docker.example');

    $required = [
        $services['werkbuch']['environment']['DB_PASSWORD'],
        $services['werkbuch']['environment']['MEILISEARCH_KEY'],
        $services['werkbuch']['environment']['APP_URL'],
        $services['werkbuch']['environment']['ADMIN_EMAIL'],
        $services['mariadb']['environment']['MARIADB_PASSWORD'],
        $services['mariadb']['environment']['MARIADB_ROOT_PASSWORD'],
        $services['meilisearch']['environment']['MEILI_MASTER_KEY'],
    ];

    foreach ($required as $value) {
        expect($value)->toContain(':?')
            ->and($default($value))->toBeNull();
    }

    foreach (['DB_PASSWORD', 'DB_ROOT_PASSWORD', 'MEILISEARCH_KEY'] as $name) {
        expect($example)->toMatch('/^'.$name.'=$/m');
    }
});

it('passes no variable empty that the base image needs set', function () use ($compose, $appServices, $default) {
    $services = $compose()['services'];

    foreach ($appServices as $name) {
        foreach ($services[$name]['environment'] as $key => $value) {
            if (preg_match(COMPOSE_BASE_PREFIXES, (string) $key) === 1) {
                expect($default($value))->not->toBe('', "{$name} passes {$key} empty by default");
            }
        }
    }

    expect($default($services['werkbuch']['environment']['TRUSTED_PROXIES']))->toBe(implode(',', TrustedRequests::PROXIES));
});

it('takes the language of the organization from APP_LOCALE', function () use ($compose) {
    expect($compose()['services']['werkbuch']['environment']['APP_LOCALE'])->toBe('${APP_LOCALE:-en}');
});

it('keeps private webhook targets off and mail on log unless set', function () use ($compose, $default) {
    $environment = $compose()['services']['werkbuch']['environment'];

    expect($default($environment['WEBHOOKS_ALLOW_PRIVATE']))->toBe('false')
        ->and($default($environment['MAIL_MAILER']))->toBe('log')
        ->and($default($environment['API_RATE_LIMIT']))->toBe('600')
        ->and($default($environment['API_SESSION_RATE_LIMIT']))->toBe('3000');
});

it('leaves REVERB_PUBLIC_PORT out: behind the proxy the browser uses the port of APP_URL (T1-M2)', function () use ($compose, $appServices) {
    foreach ($appServices as $name) {
        expect($compose()['services'][$name]['environment'])->not->toHaveKey('REVERB_PUBLIC_PORT');
    }

    expect(RepoFiles::text('.env.docker.example'))->not->toMatch('/^REVERB_PUBLIC_PORT=./m');
});

it('documents every variable of the compose file in .env.docker.example', function () use ($compose) {
    $text = RepoFiles::text('docker-compose.yml');
    $example = RepoFiles::text('.env.docker.example');

    preg_match_all('/\$\{([A-Z_]+)[:}]/', $text, $matches);
    $names = array_unique($matches[1]);

    expect($names)->not->toBeEmpty();

    foreach ($names as $name) {
        expect($example)->toMatch('/^(# )?'.$name.'=/m', "{$name} is missing in .env.docker.example");
    }

    expect($example)->not->toContain('FILESYSTEM_DISK')
        ->and($example)->not->toContain('AWS_')
        ->and($example)->toContain('# Only the variables of this file reach the containers.')
        ->and($example)->toContain('never set a variable starting with PHP_, NGINX_, SSL_, LOG_ or TRUSTED_PROXY to an')
        ->and($example)->toContain('.app-key')
        ->and($compose()['services'])->not->toBeEmpty();
});

it('hardens every werkbuch container with no-new-privileges', function () use ($compose, $appServices) {
    $services = $compose()['services'];

    foreach ($appServices as $name) {
        expect($services[$name]['security_opt'])->toBe(['no-new-privileges:true']);
    }
});

it('runs the workers with the commands of DDEV, one container per queue list', function () use ($compose) {
    $services = $compose()['services'];

    expect($services['reverb']['command'])->toBe('php artisan reverb:start --host=0.0.0.0 --port=6001')
        ->and($services['queue']['command'])->toBe('php artisan queue:work --queue=mail,default,live,notifications,bulk --sleep=1 --tries=3 --max-time=3600 --memory=384')
        ->and($services['queue-index']['command'])->toContain('--queue=search,media')
        ->and($services['queue-webhooks']['command'])->toContain('--queue=webhooks')
        ->and($services['scheduler']['command'])->toBe('php artisan schedule:work');
});

/*
 * The standalone file (phase 14, task 4b): the same stack for Dockge and Portainer, which have no .env next to the file.
 * Every value a person edits stands at the top, and the databases refuse to store the placeholder.
 */

$standalone = fn (): array => RepoFiles::yaml('docker-compose.standalone.yml');

/** The values at the top of the standalone file, by the variable they replace. */
const STANDALONE_EDITED = ['APP_URL', 'ADMIN_EMAIL', 'ADMIN_PASSWORD', 'DB_PASSWORD', 'MEILISEARCH_KEY'];

it('keeps the standalone file free of .env references and puts every edited value at the top', function () use ($standalone) {
    $text = RepoFiles::text('docker-compose.standalone.yml');
    $file = $standalone();
    $services = $file['services'];

    expect(preg_match('/(?<!\$)\$\{/', $text))->toBe(0)
        ->and(strpos($text, 'x-werkbuch:'))->toBeLessThan(strpos($text, "\nservices:"))
        ->and($file['x-werkbuch'])->toBe([
            'APP_URL' => 'https://pm.example.com',
            'ADMIN_EMAIL' => 'admin@example.com',
            'ADMIN_PASSWORD' => 'change-me',
            'DB_PASSWORD' => 'change-me',
            'MEILISEARCH_KEY' => 'change-me',
        ])
        ->and($text)->toContain('werkbuch refuses to start while a value is still change-me')
        ->and(EnsureAdmin::PLACEHOLDER)->toBe('change-me')
        ->and($services['werkbuch']['environment']['DB_PASSWORD'])->toBe($file['x-werkbuch']['DB_PASSWORD'])
        ->and($services['mariadb']['environment']['MARIADB_PASSWORD'])->toBe($file['x-werkbuch']['DB_PASSWORD'])
        ->and($services['meilisearch']['environment']['MEILI_MASTER_KEY'])->toBe($file['x-werkbuch']['MEILISEARCH_KEY']);

    // an anchor, not a copy: the three services read the very same line (editing the top changes all)
    expect($text)->toMatch('/DB_PASSWORD: &db-password change-me/')
        ->and($text)->toMatch('/MEILISEARCH_KEY: &meili-key change-me/')
        ->and(substr_count($text, '*db-password'))->toBeGreaterThanOrEqual(2)
        ->and(substr_count($text, '*meili-key'))->toBeGreaterThanOrEqual(2);
});

it('runs the standalone stack like docker-compose.yml', function () use ($compose, $standalone, $default, $appServices) {
    $stack = $compose();
    $file = $standalone();
    $edited = $file['x-werkbuch'];

    expect(array_keys($file['services']))->toBe(array_keys($stack['services']))
        ->and($file['networks'])->toBe($stack['networks'])
        ->and($file['volumes'])->toBe($stack['volumes']);

    foreach ($stack['services'] as $name => $service) {
        $mine = $file['services'][$name];

        foreach (['restart', 'healthcheck', 'networks', 'volumes', 'depends_on', 'command', 'stop_signal', 'stop_grace_period', 'security_opt', 'ulimits'] as $key) {
            expect($mine[$key] ?? null)->toBe($service[$key] ?? null, "{$name}.{$key} differs from docker-compose.yml");
        }
    }

    foreach ($appServices as $name) {
        $theirs = $stack['services'][$name]['environment'];
        $mine = $file['services'][$name]['environment'];

        expect(array_keys($mine))->toEqualCanonicalizing(array_keys($theirs), "{$name} sets other variables");

        foreach ($theirs as $key => $value) {
            $expected = in_array($key, STANDALONE_EDITED, true) ? $edited[$key] : $default($value);
            expect((string) $mine[$key])->toBe((string) $expected, "{$name} {$key}");
        }
    }

    expect($file['services']['werkbuch']['image'])->toBe('baeroe/werkbuch:latest')
        ->and($file['services']['werkbuch']['ports'])->toBe(['7740:8080'])
        ->and($file['services']['mariadb']['image'])->toBe($stack['services']['mariadb']['image'])
        ->and($file['services']['meilisearch']['image'])->toBe($stack['services']['meilisearch']['image'])
        ->and($file['services']['mariadb']['environment']['MARIADB_ROOT_HOST'])->toBe('localhost')
        ->and($file['services']['mariadb']['environment']['MARIADB_DATABASE'])->toBe('werkbuch');

    foreach (['mariadb' => ['MARIADB_USER', 'MARIADB_AUTO_UPGRADE'], 'meilisearch' => ['MEILI_ENV', 'MEILI_NO_ANALYTICS', 'MEILI_UPGRADE_DB']] as $name => $keys) {
        foreach ($keys as $key) {
            expect(array_key_exists($key, $file['services'][$name]['environment']))->toBeTrue("{$name} sets no {$key}");
            expect((string) $file['services'][$name]['environment'][$key])
                ->toBe((string) $stack['services'][$name]['environment'][$key], "{$name} {$key} differs from docker-compose.yml");
        }
    }

    foreach ($appServices as $name) {
        expect($file['services'][$name]['image'])->toBe('baeroe/werkbuch:latest');

        if ($name !== 'werkbuch') {
            expect($file['services'][$name])->not->toHaveKey('ports');
        }
    }
});

it('starts MariaDB with a command wherever its entrypoint is replaced', function () use ($compose, $standalone) {
    foreach ([$compose(), $standalone()] as $file) {
        foreach ($file['services'] as $name => $service) {
            if (isset($service['entrypoint']) && $name === 'mariadb') {
                expect($service['command'] ?? null)->not->toBeNull('mariadb replaces the entrypoint without a command');
            }
        }
    }

    // a compose entrypoint drops the CMD of the image, so mariadb would start nothing and restart in a loop
    expect($standalone()['services']['mariadb']['command'])->toBe(['--max-allowed-packet=64M'])
        ->and($standalone()['services']['mariadb']['command'])->toBe($compose()['services']['mariadb']['command'])
        ->and(RepoFiles::text('docker-compose.standalone.yml'))->toContain('docker-entrypoint.sh');
});

it('refuses the placeholder in MariaDB and Meilisearch of the standalone file before they store it', function () use ($standalone) {
    $services = $standalone()['services'];
    $mariadb = $services['mariadb'];
    $meili = $services['meilisearch'];

    expect($mariadb['entrypoint'][0])->toBe('sh')
        ->and($mariadb['entrypoint'][1])->toBe('-c')
        ->and($mariadb['entrypoint'][2])->toContain('[ "$$MARIADB_PASSWORD" = change-me ]')
        ->and($mariadb['entrypoint'][2])->toContain('exit 1')
        ->and($mariadb['entrypoint'][2])->toContain('exec docker-entrypoint.sh "$$@"')
        ->and($mariadb['entrypoint'][3])->toBe('docker-entrypoint.sh')
        ->and($mariadb['environment']['MARIADB_ROOT_PASSWORD_HASH'])->toBe('*'.str_repeat('0', 40))
        ->and($mariadb['environment'])->not->toHaveKey('MARIADB_RANDOM_ROOT_PASSWORD')
        ->and($mariadb['environment'])->not->toHaveKey('MARIADB_ROOT_PASSWORD')
        ->and($meili['entrypoint'][2])->toContain('[ "$$MEILI_MASTER_KEY" = change-me ]')
        ->and($meili['entrypoint'][2])->toContain('exit 1')
        ->and($meili['entrypoint'][2])->toContain('exec tini -- /bin/sh -c /bin/meilisearch')
        ->and($meili)->not->toHaveKey('command');
});

it('pins one Meilisearch, v1.56.1 by digest, in DDEV, every CI job and both compose files', function () use ($compose) {
    $pinned = 'getmeili/meilisearch:v1.56.1@sha256:b7ba431bf6f9b26cc86132798f3640964147a699cf23f026b74c6c05dbb1d60d';
    $jobs = RepoFiles::yaml('.github/workflows/tests.yml')['jobs'];

    expect(RepoFiles::yaml('.ddev/docker-compose.meilisearch.yaml')['services']['meilisearch']['image'])->toBe($pinned)
        ->and($compose()['services']['meilisearch']['image'])->toBe($pinned)
        ->and(RepoFiles::yaml('docker-compose.standalone.yml')['services']['meilisearch']['image'])->toBe($pinned);

    foreach (['pest', 'e2e', 'load'] as $job) {
        expect($jobs[$job]['services']['meilisearch']['image'])->toBe($pinned, "the CI job {$job} runs another Meilisearch");
    }
});

it('sends the health check of werkbuch the host of APP_URL without its port, an IPv6 host in brackets', function (string $file, string $url, string $host) {
    $test = RepoFiles::yaml($file)['services']['werkbuch']['healthcheck']['test'];
    expect(array_slice($test, 0, 3))->toBe(['CMD', 'sh', '-c']);

    // Compose turns $$ into $; a fake curl prints the Host header it was given
    $dir = sys_get_temp_dir().'/werkbuch-health-'.bin2hex(random_bytes(6));
    mkdir($dir);
    file_put_contents($dir.'/curl', "#!/bin/sh\nwhile [ \$# -gt 0 ]; do [ \"\$1\" = -H ] && echo \"\$2\"; shift; done\n");
    chmod($dir.'/curl', 0755);

    try {
        $process = new Process(['sh', '-c', str_replace('$$', '$', $test[3])], null, [
            'PATH' => $dir.':'.getenv('PATH'),
            'APP_URL' => $url,
        ]);
        $process->run();
    } finally {
        @unlink($dir.'/curl');
        @rmdir($dir);
    }

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toBe("Host: {$host}\n");
})->with(['docker-compose.yml', 'docker-compose.standalone.yml'])->with([
    'name' => ['https://pm.example.com', 'pm.example.com'],
    'name with port and path' => ['http://localhost:7740/werkbuch', 'localhost'],
    'IPv4 with port' => ['http://192.0.2.7:7740', '192.0.2.7'],
    'IPv6 with port' => ['http://[::1]:7740', '[::1]'],
    'IPv6 without port' => ['https://[2001:db8::5]/', '[2001:db8::5]'],
]);

it('lets a new Meilisearch upgrade the database of the version before, in DDEV and both compose files', function (string $file, string $service) {
    expect(RepoFiles::yaml($file)['services'][$service]['environment']['MEILI_UPGRADE_DB'] ?? null)->toBe('true');
})->with([
    'compose' => ['docker-compose.yml', 'meilisearch'],
    'standalone' => ['docker-compose.standalone.yml', 'meilisearch'],
    'DDEV' => ['.ddev/docker-compose.meilisearch.yaml', 'meilisearch'],
]);

it('runs Gotenberg hardened, pinned, only inside the stack, in both files, DDEV and the CI alike (WEBU-4)', function (string $file) {
    $services = RepoFiles::yaml($file)['services'];
    $gotenberg = $services['gotenberg'];
    $ddev = RepoFiles::yaml('.ddev/docker-compose.gotenberg.yaml')['services']['gotenberg'];
    $command = ['gotenberg', '--chromium-disable-javascript=true', '--chromium-deny-list=^file:(?!//\\/tmp/).*', '--chromium-deny-list=^(?!(file|data):).*',
        '--chromium-deny-private-ips=true', '--chromium-deny-public-ips=true'];
    $workflows = RepoFiles::text('.github/workflows/tests.yml');

    expect($gotenberg['image'])->toMatch('/^gotenberg\/gotenberg:\d+\.\d+\.\d+@sha256:[0-9a-f]{64}$/')
        ->and($gotenberg['image'])->toBe($ddev['image'])
        ->and($gotenberg['command'])->toBe($command)
        ->and($ddev['command'])->toBe($command)
        ->and($gotenberg['networks'])->toBe(['backend'])
        ->and($gotenberg)->not->toHaveKey('ports')
        ->and($services['werkbuch']['environment']['GOTENBERG_URL'])->toBe('http://gotenberg:3000')
        // the CI starts the same image with the same flags (services cannot take a command)
        ->and(substr_count($workflows, 'docker run -d --name gotenberg -p 3000:3000 '.$gotenberg['image'].' gotenberg'))->toBe(2);
    foreach (array_slice($command, 1) as $flag) {
        expect(substr_count($workflows, "'{$flag}'") + substr_count($workflows, " {$flag}\n"))->toBeGreaterThanOrEqual(2, $flag);
    }
})->with(['docker-compose.yml', 'docker-compose.standalone.yml']);
