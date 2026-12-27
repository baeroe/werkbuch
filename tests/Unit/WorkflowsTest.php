<?php

use Symfony\Component\Process\Process;
use Tests\Support\RepoFiles;

/** @return list<string> the workflow files below .github/workflows */
$workflowFiles = function (): array {
    $files = glob(repo_path('.github/workflows/*.yml')) ?: [];
    expect($files)->not->toBeEmpty('no workflow file found');

    return array_map(fn (string $file): string => '.github/workflows/'.basename($file), $files);
};

it('runs every job on a pinned runner image', function () use ($workflowFiles) {
    // ubuntu-latest moved to 26.04 on 2026-11-11, where apt could not reach security.ubuntu.com and Playwright's
    // install-deps failed: a new image is a change of its own, made in a PR that names it
    foreach ($workflowFiles() as $file) {
        $text = RepoFiles::text($file);

        expect($text)->not->toContain('-latest', "{$file} runs a job on a moving runner image");
        preg_match_all('/^\s*runs-on:\s*(.+?)\s*$/m', $text, $m);
        foreach ($m[1] as $runner) {
            expect($runner)->toMatch('/^(ubuntu-\d\d\.\d\d(-arm)?|\$\{\{ matrix\.runner \}\})$/', "{$file} runs on {$runner}");
        }
    }
});

it('pins every action by commit', function () use ($workflowFiles) {
    $seen = 0;

    foreach ($workflowFiles() as $file) {
        foreach (explode("\n", RepoFiles::text($file)) as $number => $line) {
            if (! str_contains($line, 'uses:')) {
                continue;
            }

            $seen++;
            expect(preg_match('/uses:\s*[\w.-]+\/[\w.\/-]+@[0-9a-f]{40}\s+#\s*v?\d+\.\d+\.\d+\s*$/', $line))
                ->toBe(1, $file.':'.($number + 1).' is not pinned by commit with a version comment: '.trim($line));
        }
    }

    expect($seen)->toBeGreaterThan(0, 'no uses: line found');
});

it('keeps every artifact a week at most', function () use ($workflowFiles) {
    // without retention-days an artifact stays the 90 days of the repository; on 2026-12-22 werkbuch had filled the
    // artifact storage of the account with 6 GB (WEBU-307)
    $seen = 0;

    foreach ($workflowFiles() as $file) {
        foreach (RepoFiles::yaml($file)['jobs'] as $name => $job) {
            foreach ($job['steps'] ?? [] as $step) {
                $uses = (string) ($step['uses'] ?? '');
                $days = match (true) {
                    str_starts_with($uses, 'actions/upload-artifact@') => $step['with']['retention-days'] ?? null,
                    // the build record the action uploads as an artifact of its own
                    str_starts_with($uses, 'docker/build-push-action@') => $step['env']['DOCKER_BUILD_RECORD_RETENTION_DAYS'] ?? null,
                    default => false,
                };
                if ($days === false) {
                    continue;
                }

                $seen++;
                expect($days)->toBeInt("{$file}, job {$name}: {$uses} keeps its artifact without a retention")
                    ->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(7);
            }
        }
    }

    expect($seen)->toBeGreaterThan(0, 'no step uploads an artifact');
});

it('keeps the required job named tests', function () {
    $workflow = RepoFiles::yaml('.github/workflows/tests.yml');

    expect($workflow['jobs'])->toHaveKey('tests');
    expect($workflow['jobs']['tests'])->not->toHaveKey('name');
});

it('builds both platforms without pushing', function () {
    $text = RepoFiles::text('.github/workflows/tests.yml');
    $workflow = RepoFiles::yaml('.github/workflows/tests.yml');

    expect($workflow['jobs'])->toHaveKey('image');
    $job = $workflow['jobs']['image'];

    $arches = array_column($job['strategy']['matrix']['include'], 'arch');
    expect($arches)->toContain('amd64');
    expect($arches)->toContain('arm64');
    expect(array_column($job['strategy']['matrix']['include'], 'runner'))->toBe(['ubuntu-24.04', 'ubuntu-24.04-arm']);

    expect(collect($job['steps'])->first(fn (array $step): bool => str_contains((string) ($step['uses'] ?? ''), 'docker/build-push-action'))['with'])
        ->toMatchArray(['push' => false, 'load' => true]);

    expect($text)->not->toContain('docker/login-action');
    expect($workflow['permissions']['contents'])->toBe('read');
    // on a pull request only when it changes the image (A783), on main always
    expect($workflow['on'])->toHaveKey('pull_request');
});

/**
 * Whether a step pushes an image or logs in to push one: a `push` that is not false, `push=true` in the outputs of a
 * build, `docker push`, `--push` or `imagetools create` in a script, or docker/login-action.
 */
$pushes = function (array $step): bool {
    $with = $step['with'] ?? [];
    $run = (string) ($step['run'] ?? '');

    return (array_key_exists('push', $with) && $with['push'] !== false && $with['push'] !== 'false')
        || str_contains((string) ($with['outputs'] ?? '').','.(string) ($with['output'] ?? ''), 'push=true')
        || preg_match('/\bdocker\s+push\b|--push\b|imagetools\s+create\b/', $run) === 1
        || str_contains((string) ($step['uses'] ?? ''), 'docker/login-action');
};

/** @return list<string> "<job>: <step>" of every pushing step whose step or job lacks the condition of a version tag */
$unguardedPushes = function (array $workflow) use ($pushes): array {
    $unguarded = [];

    foreach ($workflow['jobs'] as $name => $job) {
        foreach ($job['steps'] ?? [] as $index => $step) {
            $guarded = in_array("startsWith(github.ref, 'refs/tags/v')", [$step['if'] ?? null, $job['if'] ?? null], true);

            if ($pushes($step) && ! $guarded) {
                $unguarded[] = $name.': '.($step['name'] ?? $step['uses'] ?? $index);
            }
        }
    }

    return $unguarded;
};

it('recognizes every way a step pushes an image', function () use ($pushes) {
    $pushing = [
        ['uses' => 'docker/build-push-action@x', 'with' => ['push' => true]],
        ['uses' => 'docker/build-push-action@x', 'with' => ['push' => '${{ github.event_name != \'pull_request\' }}']],
        ['uses' => 'docker/build-push-action@x', 'with' => ['outputs' => 'type=image,name=baeroe/werkbuch,push=true']],
        ['uses' => 'docker/bake-action@x', 'with' => ['push' => 'true']],
        ['run' => 'docker push baeroe/werkbuch:latest'],
        ['run' => "docker buildx build \\\n  --push ."],
        ['run' => 'docker buildx imagetools create -t baeroe/werkbuch:1 x'],
        ['uses' => 'docker/login-action@x'],
    ];

    foreach ($pushing as $index => $step) {
        expect($pushes($step))->toBeTrue("step {$index} pushes and was not recognized");
    }

    expect($pushes(['uses' => 'docker/build-push-action@x', 'with' => ['push' => false, 'load' => true]]))->toBeFalse()
        ->and($pushes(['run' => 'docker buildx imagetools inspect baeroe/werkbuch:1']))->toBeFalse()
        ->and($pushes(['run' => 'scripts/compose-smoke.sh']))->toBeFalse();
});

it('pushes only in steps or jobs that run for version tags', function () use ($workflowFiles, $pushes, $unguardedPushes) {
    foreach ($workflowFiles() as $file) {
        expect($unguardedPushes(RepoFiles::yaml($file)))->toBe([], "{$file} pushes outside a version tag");
    }

    $docker = RepoFiles::yaml('.github/workflows/docker.yml');
    $pushing = [];
    foreach ($docker['jobs'] as $name => $job) {
        foreach ($job['steps'] as $step) {
            if ($pushes($step)) {
                $pushing[] = $name.': '.($step['name'] ?? explode('@', (string) $step['uses'])[0]);
            }
        }
    }
    expect($pushing)->toBe([
        'build: Docker Hub login',
        'build: Push the image by digest',
        'merge: docker/login-action',
        'merge: Create the manifest',
    ]);

    // the guard sees a job without the condition: the merge job only pushes because its job runs for tags
    $mutated = $docker;
    unset($mutated['jobs']['merge']['if']);
    expect($unguardedPushes($mutated))->toBe(['merge: Create the manifest']);
});

it('passes expressions to scripts through the environment', function () {
    foreach (['.github/workflows/docker.yml', '.github/workflows/dockerhub.yml', '.github/workflows/docs.yml'] as $file) {
        $runs = 0;

        foreach (RepoFiles::yaml($file)['jobs'] as $name => $job) {
            foreach ($job['steps'] ?? [] as $index => $step) {
                if (isset($step['run'])) {
                    $runs++;
                    expect(str_contains($step['run'], '${{'))->toBeFalse("{$file} {$name} step {$index} puts an expression into its script");
                }
            }
        }

        expect($runs)->toBeGreaterThan(0, "{$file} has no script");
    }
});

/** @return list<array<string, mixed>> the steps of a job, in order */
$steps = fn (array $workflow, string $job): array => $workflow['jobs'][$job]['steps'];

it('pushes images only for version tags, after the smoke', function () {
    $workflow = RepoFiles::yaml('.github/workflows/docker.yml');
    $on = $workflow['on'];

    expect(array_keys($on))->toEqualCanonicalizing(['push', 'workflow_dispatch']);
    expect($on['push'])->toBe(['tags' => ['v*']]);

    $onlyTags = "startsWith(github.ref, 'refs/tags/v')";
    $smoke = null;
    $firstPush = null;

    foreach ($workflow['jobs'] as $name => $job) {
        foreach ($job['steps'] as $index => $step) {
            $pushes = str_contains((string) ($step['uses'] ?? ''), 'docker/login-action')
                || str_contains((string) ($step['with']['outputs'] ?? ''), 'push=true');

            if ($pushes) {
                expect($step['if'] ?? '')->toBe($onlyTags, "{$name} step {$index} pushes without the tag condition");
            }

            if ($name === 'build' && str_contains((string) ($step['run'] ?? ''), 'compose-smoke.sh')) {
                $smoke = $index;
            }

            if ($name === 'build' && $pushes && str_contains((string) ($step['with']['outputs'] ?? ''), 'push=true')) {
                $firstPush ??= $index;
            }
        }
    }

    expect($smoke)->not->toBeNull('the job build has no smoke step');
    expect($firstPush)->not->toBeNull('the job build has no pushing build');
    expect($smoke)->toBeLessThan($firstPush);

    expect($workflow['permissions'])->toBe(['contents' => 'read']);
    expect($workflow['jobs']['release']['permissions'])->toBe(['contents' => 'write']);
    expect($workflow['jobs']['build'])->not->toHaveKey('permissions');
    expect($workflow['jobs']['merge'])->not->toHaveKey('permissions');
    expect($workflow['jobs']['merge']['if'])->toBe($onlyTags);
    expect($workflow['jobs']['release']['if'])->toBe($onlyTags);
    expect($workflow['jobs']['merge']['needs'])->toBe('build');
    expect($workflow['jobs']['release']['needs'])->toBe('merge');
});

it('checks version and notes before anything is built', function () use ($steps) {
    $workflow = RepoFiles::yaml('.github/workflows/docker.yml');
    $runs = array_values(array_filter($steps($workflow, 'build'), fn (array $step): bool => isset($step['run'])));

    expect($runs[0]['run'])->toContain('scripts/release-version.sh "${GITHUB_REF_NAME#v}"');
    expect($runs[1]['run'])->toContain('scripts/release-notes.sh "${GITHUB_REF_NAME#v}" > /dev/null');

    foreach ([0, 1] as $i) {
        expect($runs[$i]['if'])->toBe("startsWith(github.ref, 'refs/tags/v')");
    }

    $uses = array_map(fn (array $step): string => explode('@', (string) ($step['uses'] ?? ''))[0], $steps($workflow, 'build'));
    // checkout, the two checks, buildx: the first build comes after them
    expect(array_search('docker/build-push-action', $uses, true))->toBeGreaterThan(3);
});

it('syncs the description only while the repository exists', function () use ($steps) {
    $workflow = RepoFiles::yaml('.github/workflows/dockerhub.yml');
    $text = RepoFiles::text('.github/workflows/dockerhub.yml');

    expect(array_keys($workflow['on']))->toEqualCanonicalizing(['push', 'workflow_run', 'workflow_dispatch']);
    expect($workflow['on']['workflow_run']['workflows'])->toBe(['Docker image']);
    expect($text)->toContain('https://hub.docker.com/v2/repositories/baeroe/werkbuch/');
    expect($text)->toContain('::notice::');

    $sync = collect($steps($workflow, 'sync'))->first(fn (array $step): bool => str_contains((string) ($step['uses'] ?? ''), 'peter-evans/dockerhub-description'));
    expect($sync['if'])->toBe("steps.hub.outputs.exists == 'true'");
    expect($sync['with']['repository'])->toBe('baeroe/werkbuch');
    expect(strlen($sync['with']['short-description']))->toBeLessThanOrEqual(100);
    expect($workflow['jobs']['sync']['if'])->toContain("github.event.workflow_run.event == 'push'")
        ->and($workflow['jobs']['sync']['if'])->toContain("(github.event_name == 'workflow_dispatch' && github.ref == 'refs/heads/main')");
});

/** @return list<string> the Playwright projects of e2e/playwright.config.ts, `setup` left out, in their order */
$playwrightProjects = function (): array {
    preg_match_all("/\\['([\\w-]+)',\\s*\\w+,\\s*'(?:light|dark)'\\]/", RepoFiles::text('e2e/playwright.config.ts'), $matches);
    expect($matches[1])->toHaveCount(2, 'e2e/playwright.config.ts names other than two projects');

    return $matches[1];
};

/** @return array<string, mixed> the first step of a job whose `uses` starts with `$action` and whose `with` holds all of `$with` */
$stepUsing = function (array $job, string $action, array $with = []): array {
    foreach ($job['steps'] as $step) {
        if (str_starts_with((string) ($step['uses'] ?? ''), $action.'@') && array_intersect_assoc($with, $step['with'] ?? []) === $with) {
            return $step;
        }
    }

    throw new RuntimeException("no step uses {$action} with ".json_encode($with));
};

/** @return list<string> the scripts of the `run:` steps of a job */
$runs = fn (array $job): array => array_values(array_map(fn (array $step): string => (string) $step['run'], array_filter($job['steps'], fn (array $step): bool => isset($step['run']))));

/** @return int the number of Pest shards, the same in the matrix, the command, the name and the merge */
$shards = function (array $jobs): int {
    $pest = $jobs['pest'];
    $count = count($pest['strategy']['matrix']['shard']);

    expect($pest['strategy']['matrix']['shard'])->toBe(range(1, $count))
        ->and($pest['name'])->toBe('pest (${{ matrix.shard }}/'.$count.')')
        ->and($pest['env']['SHARD'])->toBe('${{ matrix.shard }}');

    return $count;
};

it('runs Pest on shards with coverage', function () use ($shards, $stepUsing) {
    $jobs = RepoFiles::yaml('.github/workflows/tests.yml')['jobs'];
    $pest = $jobs['pest'];
    $count = $shards($jobs);

    // a shard of each test file a run, and its coverage for the merge; every shard runs to its end
    $run = collect($pest['steps'])->firstWhere('name', 'Pest with coverage')['run'];
    expect($run)->toBe('vendor/bin/pest --shard="$SHARD/'.$count.'" --coverage-php="coverage/pest-$SHARD.cov" --log-junit="coverage/pest-$SHARD.xml"')
        ->and($pest['strategy']['fail-fast'])->toBeFalse()
        ->and($count)->toBeGreaterThanOrEqual(2);

    expect($stepUsing($pest, 'actions/upload-artifact', ['name' => 'pest-coverage-${{ matrix.shard }}'])['with'])
        ->toMatchArray(['path' => 'coverage/pest-${{ matrix.shard }}.cov', 'if-no-files-found' => 'error']);

    // PCOV in the shards, the services of the one job they replace
    expect($stepUsing($pest, 'shivammathur/setup-php')['with']['coverage'])->toBe('pcov')
        ->and(array_keys($pest['services']))->toEqualCanonicalizing(['mariadb', 'meilisearch', 'mailpit']);

    // tests/.pest/shards.json balances the shards by time and knows the classes of the suite
    $timings = json_decode(RepoFiles::text('tests/.pest/shards.json'), true)['timings'];
    expect(count($timings))->toBeGreaterThan(400)
        ->and($timings)->toHaveKey('Tests\\Unit\\WorkflowsTest');
});

it('gates the required check on lint, every shard, Vitest and the merged coverage', function () use ($shards, $stepUsing) {
    $jobs = RepoFiles::yaml('.github/workflows/tests.yml')['jobs'];
    $gate = $jobs['tests'];

    // a failed or skipped job makes it fail; a run a newer push cancelled merges nothing (A781)
    expect($gate['needs'])->toEqualCanonicalizing(['lint', 'pest', 'e2e-build'])
        ->and($gate['if'])->toBe('!cancelled()');

    $first = $gate['steps'][0];
    expect($first['name'])->toBe('The checks passed')
        ->and($first['env'])->toBe(['LINT' => '${{ needs.lint.result }}', 'PEST' => '${{ needs.pest.result }}', 'VITEST' => '${{ needs.e2e-build.result }}'])
        ->and($first['run'])->toContain('!= success')
        ->and($first['run'])->toContain('exit "$failed"');

    expect($stepUsing($gate, 'actions/download-artifact', ['pattern' => 'pest-coverage-*'])['with'])
        ->toMatchArray(['path' => 'coverage/pest', 'merge-multiple' => false]);
    $last = end($gate['steps']);
    expect($last['run'])->toBe('php scripts/pest-coverage.php coverage/pest '.$shards($jobs));

    // the gate itself runs no suite
    expect(collect($gate)->get('services'))->toBeNull();
});

it('gives the gate a quarter of an hour and every shard half an hour', function () {
    $jobs = RepoFiles::yaml('.github/workflows/tests.yml')['jobs'];

    // a shard takes a few minutes (WEBU-46); the time the gate waits for the jobs it needs does not count
    expect($jobs['tests']['timeout-minutes'])->toBe(15)
        ->and($jobs['pest']['timeout-minutes'])->toBe(30);
});

it('runs Pest once more at 23:59 in UTC and in Europe/Berlin, with the services and the environment of the shards (WEBU-324)', function () {
    $jobs = RepoFiles::yaml('.github/workflows/tests.yml')['jobs'];
    $midnight = $jobs['pest-midnight'];
    $step = collect($midnight['steps'])->firstWhere('name', 'Pest at 23:59');

    expect($midnight['strategy']['matrix']['zone'])->toBe(['UTC', 'Europe/Berlin'])
        ->and($step['env'])->toBe(['TEST_CLOCK' => '23:59 ${{ matrix.zone }}'])
        ->and($step['run'])->toBe('vendor/bin/pest --shard="$SHARD/'.count($midnight['strategy']['matrix']['shard']).'"')
        ->and($midnight['services'])->toBe($jobs['pest']['services'])
        ->and($midnight['env'])->toBe($jobs['pest']['env']);
});

it('starts the long jobs that are no required check after the Pest shards', function () {
    $jobs = RepoFiles::yaml('.github/workflows/tests.yml')['jobs'];

    // the runners of the account are few and shared by every run: the shards of the required check get them first (A785)
    foreach (['e2e', 'load', 'image', 'clickdummy', 'pest-midnight'] as $id) {
        expect((array) $jobs[$id]['needs'])->toContain('pest')
            ->and($jobs[$id]['if'])->toStartWith('!cancelled()');
    }
});

/** The condition of the long jobs: on main and on pull requests against main only, not into the branch of an epic (A821). */
$mainOnly = " && (github.event_name == 'push' || github.base_ref == 'main')";

it('runs the long jobs on main and on pull requests against main only, the gate on every pull request', function () use ($mainOnly) {
    $workflow = RepoFiles::yaml('.github/workflows/tests.yml');
    $jobs = $workflow['jobs'];

    // a child of an epic waits for the gate alone, the pull request of the epic against main runs everything (WEBU-143)
    expect($workflow['on']['push']['branches'])->toBe(['main']);
    foreach (['e2e', 'e2e-coverage', 'load', 'image', 'clickdummy', 'pest-midnight'] as $id) {
        expect($jobs[$id]['if'])->toEndWith($mainOnly, $id);
    }
    foreach (['changes', 'lint', 'pest', 'e2e-build', 'tests', 'docs', 'runner'] as $id) {
        expect($jobs[$id]['if'] ?? '')->not->toContain('base_ref', $id);
    }
});

it('lints without coverage', function () use ($stepUsing, $runs) {
    $lint = RepoFiles::yaml('.github/workflows/tests.yml')['jobs']['lint'];

    // with PCOV loaded Pint took more than three minutes (A782)
    expect($stepUsing($lint, 'shivammathur/setup-php')['with']['coverage'])->toBe('none')
        ->and($runs($lint))->toContain('vendor/bin/pint --test --parallel')
        ->and($runs($lint))->toContain('vendor/bin/phpstan analyse --no-progress --memory-limit=1G')
        ->and($runs($lint))->toContain('pnpm typecheck')
        ->and($runs($lint))->toContain('pnpm build');
});

it('fails lint when a commit tracks a file under storage/ besides its .gitignore files', function () {
    $steps = RepoFiles::yaml('.github/workflows/tests.yml')['jobs']['lint']['steps'];
    $script = array_column($steps, 'run', 'name')['Nothing tracked under storage/'];
    $repo = sys_get_temp_dir().'/storage-check-'.bin2hex(random_bytes(4));
    $git = fn (string ...$args) => (new Process(['git', ...$args], $repo))->mustRun();
    $check = function () use ($script, $repo): Process {
        $process = new Process(['bash', '-e', '-c', $script], $repo);
        $process->run();

        return $process;
    };

    mkdir("{$repo}/storage/logs", recursive: true);
    file_put_contents("{$repo}/storage/logs/.gitignore", "*\n!.gitignore\n");
    $git('init', '-q');
    $git('add', '.');
    expect($check()->getExitCode())->toBe(0);

    file_put_contents("{$repo}/storage/tools.json", '{}');
    $git('add', '.');
    $failed = $check();
    expect($failed->getExitCode())->toBe(1)
        ->and($failed->getOutput())->toContain('storage/tools.json');

    (new Process(['rm', '-rf', $repo]))->run();
});

/** @return array<string, string> what scripts/ci-changes.sh writes for the paths on stdin (or its arguments) */
$changes = function (array $paths, array $arguments = []): array {
    $process = new Process(['bash', repo_path('scripts/ci-changes.sh'), ...$arguments]);
    $process->setInput(implode("\n", $paths).($paths === [] ? '' : "\n"));
    $process->mustRun();

    return collect(explode("\n", trim($process->getOutput())))
        ->mapWithKeys(fn (string $line): array => [explode('=', $line)[0] => explode('=', $line)[1]])
        ->all();
};

it('runs the image and the load suite only for what concerns them, and always on main', function () use ($changes, $mainOnly) {
    $jobs = RepoFiles::yaml('.github/workflows/tests.yml')['jobs'];

    foreach (['image' => 'image', 'load' => 'load'] as $job => $output) {
        expect($jobs[$job]['needs'])->toBe(['changes', 'pest'])
            ->and($jobs[$job]['if'])->toBe("!cancelled() && needs.changes.outputs.{$output} == 'true'".$mainOnly);
    }

    $detect = collect($jobs['changes']['steps'])->firstWhere('id', 'paths');
    expect($detect['run'])->toContain('git diff --name-only HEAD^1 HEAD | scripts/ci-changes.sh')
        ->and($detect['run'])->toContain('scripts/ci-changes.sh all')
        ->and($detect['env']['EVENT'])->toBe('${{ github.event_name }}')
        ->and($jobs['changes']['steps'][0]['with']['fetch-depth'])->toBe(2)
        ->and($jobs['changes']['outputs'])->toBe(['image' => '${{ steps.paths.outputs.image }}', 'load' => '${{ steps.paths.outputs.load }}']);

    expect($changes([], ['all']))->toBe(['image' => 'true', 'load' => 'true'])
        ->and($changes([]))->toBe(['image' => 'false', 'load' => 'false'])
        ->and($changes(['resources/js/app.tsx', 'docs/en/setup.md', 'e2e/tests/board.spec.ts']))->toBe(['image' => 'false', 'load' => 'false'])
        ->and($changes(['app/Models/WorkItem.php']))->toBe(['image' => 'false', 'load' => 'true'])
        ->and($changes(['config/scout.php']))->toBe(['image' => 'false', 'load' => 'true'])
        ->and($changes(['database/migrations/x.php']))->toBe(['image' => 'false', 'load' => 'true'])
        ->and($changes(['tests/Load/ApiLoadTest.php']))->toBe(['image' => 'false', 'load' => 'true'])
        ->and($changes(['docker/nginx/conf.d/00-werkbuch.conf']))->toBe(['image' => 'true', 'load' => 'false'])
        ->and($changes(['Dockerfile']))->toBe(['image' => 'true', 'load' => 'false'])
        ->and($changes(['runner/internal/git/git.go']))->toBe(['image' => 'true', 'load' => 'false'])
        ->and($changes(['docker-compose.standalone.yml']))->toBe(['image' => 'true', 'load' => 'false'])
        ->and($changes(['composer.lock']))->toBe(['image' => 'true', 'load' => 'true'])
        ->and($changes(['.github/workflows/tests.yml']))->toBe(['image' => 'true', 'load' => 'true'])
        ->and($changes(['scripts/ci-changes.sh']))->toBe(['image' => 'true', 'load' => 'true']);

    // the Docker, runner and compose paths and what the image runs at its start (version, routes, boot, rules of the
    // agents) make it run; any other change of the app reaches the image only on main
    foreach (['Dockerfile', '.dockerignore', 'docker/entrypoint.d/99-werkbuch.sh', 'resources/runner/install.sh', 'scripts/compose-smoke.mjs',
        'config/werkbuch.php', 'routes/api.php', 'bootstrap/app.php', 'resources/agents/rules/en/task.md'] as $path) {
        expect($changes([$path])['image'])->toBe('true', $path);
    }
});

it('runs each Playwright project in two shards', function () use ($playwrightProjects, $stepUsing, $runs, $mainOnly) {
    $jobs = RepoFiles::yaml('.github/workflows/tests.yml')['jobs'];
    $e2e = $jobs['e2e'];

    // a project alone ran up to 53 of its 60 minutes on a slow runner (WEBU-217)
    expect($e2e['strategy']['matrix']['project'])->toBe($playwrightProjects())
        ->and($e2e['strategy']['matrix']['shard'])->toBe([1, 2])
        ->and($e2e['strategy']['fail-fast'])->toBeFalse()
        ->and($e2e['timeout-minutes'])->toBeLessThanOrEqual(60)
        ->and($e2e['needs'])->toBe(['e2e-build', 'pest'])
        ->and($e2e['if'])->toBe("!cancelled() && needs.e2e-build.result == 'success'".$mainOnly)
        ->and($e2e['env']['E2E_PROJECT'])->toBe('${{ matrix.project }}')
        ->and($e2e['env']['E2E_SHARD'])->toBe('${{ matrix.shard }}');

    // the build of the job e2e-build, never one of its own
    expect($stepUsing($e2e, 'actions/download-artifact', ['name' => 'e2e-build'])['with']['path'])->toBe('public/build');

    $tests = collect($e2e['steps'])->first(fn (array $step): bool => str_contains((string) ($step['run'] ?? ''), 'pnpm --dir e2e test'));
    expect($tests['run'])->toBe('pnpm --dir e2e test --project=setup --project="$E2E_PROJECT" --shard="$E2E_SHARD/2"')
        ->and($tests['env']['E2E_MERGE'])->toBe('0')
        ->and($tests['id'])->toBe('tests');

    // a database, a search, a mailbox, a Reverb and workers of its own per project
    expect(array_keys($e2e['services']))->toEqualCanonicalizing(['mariadb', 'mailpit', 'meilisearch']);
    expect(implode("\n", $runs($e2e)))->toContain('php artisan queue:work --queue=webhooks');

    // Reverb listens on the port the app sends to and the browser connects to (e2e/ci.env)
    $reverb = collect($runs($e2e))->first(fn (string $run): bool => str_contains($run, 'php artisan reverb:start'));
    expect(preg_match('/reverb:start --host=127\.0\.0\.1 --port=(\d+) /', (string) $reverb, $port))->toBe(1, 'the step that starts Reverb');
    expect($reverb)->toContain("http://127.0.0.1:{$port[1]}/up");
    foreach (['REVERB_PORT', 'REVERB_SERVER_PORT', 'REVERB_PUBLIC_PORT'] as $name) {
        expect(RepoFiles::text('e2e/ci.env'))->toContain("\n{$name}={$port[1]}\n");
    }
});

it('uploads one remapped coverage file per shard', function () use ($stepUsing) {
    $e2e = RepoFiles::yaml('.github/workflows/tests.yml')['jobs']['e2e'];

    $remap = collect($e2e['steps'])->first(fn (array $step): bool => str_contains((string) ($step['run'] ?? ''), '--remap-only'));
    expect($remap['run'])->toBe('node scripts/coverage-merge.mjs --remap-only --out "coverage/e2e-$E2E_PROJECT-$E2E_SHARD.json"')
        ->and($remap['if'])->toBe("!cancelled() && steps.tests.outcome != 'skipped'");

    $upload = $stepUsing($e2e, 'actions/upload-artifact', ['name' => 'e2e-coverage-${{ matrix.project }}-${{ matrix.shard }}']);
    // the one mapped file, never the raw files of coverage/e2e (hundreds of MB per shard)
    expect($upload['with']['path'])->toBe('coverage/e2e-${{ matrix.project }}-${{ matrix.shard }}.json')
        ->and($upload['with']['if-no-files-found'])->toBe('error')
        ->and($upload['if'])->toBe($remap['if']);

    expect($stepUsing($e2e, 'actions/upload-artifact', ['name' => 'e2e-results-${{ matrix.project }}-${{ matrix.shard }}'])['if'])
        ->toBe("failure() || steps.slow.outputs.found == 'true'");
});

// WEBU-300: a request that stood for seconds shows in the run and leaves its logs, even when the tests passed
it('shows the slow requests of the e2e server as warnings and keeps their logs', function () {
    $e2e = RepoFiles::yaml('.github/workflows/tests.yml')['jobs']['e2e'];
    $slow = collect($e2e['steps'])->firstWhere('id', 'slow');

    expect(RepoFiles::text('e2e/ci.env'))->toMatch('/\nSLOW_REQUEST_MS=[1-9]\d*\n/')
        ->and($slow['if'])->toBe("!cancelled() && steps.tests.outcome != 'skipped'")
        ->and($slow['run'])->toContain("grep -s 'Slow request' storage/logs/laravel.log")
        ->toContain('::warning title=Slow request::')
        ->toContain("echo 'found=true' >> \"\$GITHUB_OUTPUT\"");
});

it('merges the coverage of every shard by name with the gate', function () use ($playwrightProjects, $stepUsing, $runs, $mainOnly) {
    $merge = RepoFiles::yaml('.github/workflows/tests.yml')['jobs']['e2e-coverage'];

    // needs.e2e-build is only readable for a job that needs it
    expect($merge['needs'])->toEqualCanonicalizing(['e2e-build', 'e2e'])
        ->and($merge['if'])->toBe("!cancelled() && needs.e2e-build.result == 'success'".$mainOnly);

    expect($stepUsing($merge, 'actions/download-artifact', ['name' => 'unit-coverage'])['with']['path'])->toBe('coverage/unit');
    expect($stepUsing($merge, 'actions/download-artifact', ['pattern' => 'e2e-coverage-*'])['with'])
        ->toMatchArray(['path' => 'coverage/e2e', 'merge-multiple' => false]);

    $shards = collect($playwrightProjects())->crossJoin([1, 2])->map(fn (array $shard): string => implode('-', $shard));
    expect($runs($merge))->toContain('pnpm coverage:merge --expect-shards='.$shards->implode(','));

    $report = $stepUsing($merge, 'actions/upload-artifact', ['name' => 'frontend-coverage']);
    expect($report['with']['path'])->toBe('coverage/merged')
        ->and($report['if'])->toBe('failure()');

    // the coverage can reach 100 % while tests failed: the last step fails with the projects
    $last = end($merge['steps']);
    expect($last['if'])->toBe("!cancelled() && needs.e2e.result != 'success'")
        ->and($last['run'])->toContain('exit 1');
});

it('builds the coverage build once', function () use ($stepUsing, $runs) {
    $jobs = RepoFiles::yaml('.github/workflows/tests.yml')['jobs'];
    $build = $jobs['e2e-build'];

    expect($runs($build))->toContain('pnpm build:coverage')
        ->and($runs($build))->toContain('pnpm test:coverage');

    expect($stepUsing($build, 'actions/upload-artifact', ['name' => 'e2e-build'])['with'])
        ->toMatchArray(['path' => 'public/build', 'retention-days' => 1, 'if-no-files-found' => 'error']);
    expect($stepUsing($build, 'actions/upload-artifact', ['name' => 'unit-coverage'])['with'])
        ->toMatchArray(['path' => 'coverage/unit/coverage-final.json', 'retention-days' => 1, 'if-no-files-found' => 'error']);

    foreach ($jobs as $name => $job) {
        if ($name !== 'e2e-build') {
            expect(str_contains(implode("\n", $runs($job)), 'build:coverage'))->toBeFalse("{$name} builds the coverage build again");
        }
    }

    // Vitest runs once, in e2e-build; the required job needs that job for its gate (A781)
    foreach ($jobs as $name => $job) {
        if ($name !== 'e2e-build') {
            expect(str_contains(implode("\n", $runs($job)), 'test:coverage'))->toBeFalse("{$name} runs Vitest again");
        }
    }
    expect($jobs['tests']['needs'])->toContain('e2e-build');
});

it('names the e2e jobs for what they do and none of them like the required check', function () {
    $jobs = RepoFiles::yaml('.github/workflows/tests.yml')['jobs'];

    expect($jobs['e2e-build']['name'])->toBe('e2e build (coverage build, Vitest)')
        ->and($jobs['e2e']['name'])->toBe('e2e (${{ matrix.project }} ${{ matrix.shard }}/2)')
        ->and($jobs['e2e-coverage']['name'])->toBe('e2e coverage (merge, 100 % lines)');

    foreach ($jobs as $id => $job) {
        if ($id !== 'tests') {
            expect($job['name'] ?? $id)->not->toBe('tests', "{$id} shows up as the required check tests");
        }
    }
});

it('runs the load suite outside the required job', function () use ($stepUsing, $runs) {
    $jobs = RepoFiles::yaml('.github/workflows/tests.yml')['jobs'];
    $load = $jobs['load'];

    // Pest directly: `php artisan test` puts --configuration=phpunit.xml in front and ends with exit code 1 (K10)
    expect($runs($load))->toContain('vendor/bin/pest --configuration=phpunit.load.xml')
        ->and($load['timeout-minutes'])->toBe(40)
        ->and($load['name'] ?? 'load')->not->toBe('tests');

    // a database `load` and a real Meilisearch of its own
    expect(array_keys($load['services']))->toEqualCanonicalizing(['mariadb', 'meilisearch'])
        ->and($load['services']['mariadb']['env']['MARIADB_DATABASE'])->toBe('load')
        ->and($load['services']['mariadb']['image'])->toBe($jobs['pest']['services']['mariadb']['image'])
        ->and($load['services']['meilisearch']['image'])->toBe($jobs['pest']['services']['meilisearch']['image']);

    // the buffer pool of DDEV's MariaDB (1 GiB), set before the suite seeds and measures
    $names = array_map(fn (array $step) => $step['name'] ?? null, $load['steps']);
    $pool = array_search('MariaDB buffer pool', $names, true);
    expect($pool)->toBeInt('no step sets the buffer pool')
        ->and($load['steps'][$pool]['run'])->toContain('SET GLOBAL innodb_buffer_pool_size = 1073741824')
        ->and($pool)->toBeLessThan(array_search('Load suite', $names, true));

    // the table of the measurements, also when a row fails
    $upload = $stepUsing($load, 'actions/upload-artifact', ['name' => 'load-budget']);
    expect($upload['with']['path'])->toBe('storage/logs/load-budget.md')
        ->and($upload['if'])->toBe('always()');

    // the required job and its shards never run the load suite
    foreach (['tests', 'pest'] as $id) {
        expect(str_contains(implode("\n", $runs($jobs[$id])), 'phpunit.load.xml'))->toBeFalse("the job {$id} runs the load suite");
    }
});

it('gives the MariaDB of every job that runs the app the max_allowed_packet of the stack', function () {
    $jobs = RepoFiles::yaml('.github/workflows/tests.yml')['jobs'];
    $compose = RepoFiles::yaml('docker-compose.yml')['services']['mariadb']['command'];
    expect($compose)->toBe(['--max-allowed-packet=64M']);

    // the step before the first connection of the app: the suite, the load suite, the migration of the e2e database
    foreach (['pest' => 'Pest with coverage', 'load' => 'Load suite', 'e2e' => 'Migrate'] as $id => $first) {
        $names = array_map(fn (array $step) => $step['name'] ?? null, $jobs[$id]['steps']);
        $packet = array_search('MariaDB packet', $names, true);
        expect($packet)->toBeInt("{$id} sets no max_allowed_packet")
            ->and($jobs[$id]['steps'][$packet]['run'])->toContain('SET GLOBAL max_allowed_packet = '.(64 * 1_048_576))
            ->and($jobs[$id]['steps'][$packet]['run'])->toContain('exit($size === '.(64 * 1_048_576).' ? 0 : 1)')
            ->and($packet)->toBeLessThan(array_search($first, $names, true), "{$id} sets the packet after {$first}");
    }
});

it('checks the runner in a job of its own', function () use ($stepUsing, $runs) {
    $jobs = RepoFiles::yaml('.github/workflows/tests.yml')['jobs'];
    $runner = $jobs['runner'];

    // Go from the go.mod of the runner, vet and the tests with the race detector (spec 14), never the required check
    expect($stepUsing($runner, 'actions/setup-go')['with']['go-version-file'])->toBe('runner/go.mod')
        ->and($runner['defaults']['run']['working-directory'])->toBe('runner')
        ->and($runner['name'] ?? 'runner')->not->toBe('tests')
        ->and($runner)->not->toHaveKey('needs');
    $script = implode("\n", $runs($runner));
    expect($script)->toContain('go vet ./...')
        ->toContain('go test -race -count=1 ./...')
        ->toContain('gofmt -l .');

    // static binaries without cgo (go-keyring and gopsutil run without it, spec 8.2)
    $build = collect($runner['steps'])->firstWhere('name', 'Build without cgo');
    expect($build['env']['CGO_ENABLED'])->toBe('0')
        ->and($build['run'])->toContain('GOOS=darwin GOARCH=arm64')->toContain('GOOS=linux GOARCH=amd64');

    // the required job and its shards never build Go
    foreach (['tests', 'pest'] as $id) {
        expect(str_contains(implode("\n", $runs($jobs[$id])), 'go test'))->toBeFalse("the job {$id} runs the runner");
    }
});

it('deploys the docs only from main', function () {
    $workflow = RepoFiles::yaml('.github/workflows/docs.yml');

    expect(array_keys($workflow['on']))->toEqualCanonicalizing(['push', 'workflow_dispatch'])
        ->and($workflow['on']['push']['branches'])->toBe(['main'])
        // the compose files are embedded in the setup, the lockfile holds VitePress; plans and notes under docs/ are not
        // published (a negated pattern only takes out what a pattern before it took in)
        ->and($workflow['on']['push']['paths'])->toBe(['docs/**', '!docs/superpowers/**', '!docs/history/**', 'docker-compose.yml', 'docker-compose.standalone.yml', 'pnpm-lock.yaml', '.github/workflows/docs.yml'])
        ->and($workflow['permissions'])->toBe(['contents' => 'read'])
        ->and($workflow['concurrency'])->toBe(['group' => 'pages', 'cancel-in-progress' => false]);

    // started by hand on another branch it builds, but never deploys
    expect($workflow['jobs']['deploy']['if'])->toContain("github.ref == 'refs/heads/main'");
});

it('pins the pages actions', function () use ($stepUsing) {
    $jobs = RepoFiles::yaml('.github/workflows/docs.yml')['jobs'];
    $text = RepoFiles::text('.github/workflows/docs.yml');

    expect($stepUsing($jobs['build'], 'actions/upload-pages-artifact')['with']['path'])->toBe('docs/.vitepress/dist')
        ->and($stepUsing($jobs['deploy'], 'actions/deploy-pages'))->toHaveKey('id')
        ->and($text)->toMatch('/uses: actions\/upload-pages-artifact@[0-9a-f]{40} # v\d+\.\d+\.\d+\n/')
        ->and($text)->toMatch('/uses: actions\/deploy-pages@[0-9a-f]{40} # v\d+\.\d+\.\d+\n/');
});

it('skips the deploy with a notice while Pages is off', function () use ($runs) {
    $jobs = RepoFiles::yaml('.github/workflows/docs.yml')['jobs'];

    // the job asks GitHub whether Pages is on, with the token of the run and only the right to read Pages
    expect($jobs['pages']['permissions'])->toBe(['pages' => 'read'])
        ->and($jobs['pages']['outputs']['enabled'])->toBe('${{ steps.pages.outputs.enabled }}');
    $check = collect($jobs['pages']['steps'])->firstWhere('id', 'pages');
    expect($check['env'])->toMatchArray(['GH_TOKEN' => '${{ github.token }}', 'REPOSITORY' => '${{ github.repository }}'])
        ->and($check['run'])->toContain('gh api --include "repos/$REPOSITORY/pages"')
        ->toContain('200)')
        // only a site that deploys from GitHub Actions takes the deployment; one from a branch gets a notice
        ->toContain('build_type=$(gh api "repos/$REPOSITORY/pages" --jq .build_type)')
        ->toContain('if [ "$build_type" = workflow ]; then'."\n".'      echo "enabled=true"')
        ->toContain('::notice title=GitHub Pages::Pages deploys from a branch')
        ->toContain('404)')
        ->toContain('echo "enabled=false"')
        ->toContain('::notice title=GitHub Pages::Pages is not enabled for this repository')
        ->toContain('exit 1');

    expect($jobs['deploy']['needs'])->toBe(['pages', 'build'])
        ->and($jobs['deploy']['if'])->toContain("needs.pages.outputs.enabled == 'true'")
        ->and($jobs['deploy']['permissions'])->toBe(['pages' => 'write', 'id-token' => 'write'])
        ->and($jobs['deploy']['environment']['name'])->toBe('github-pages');

    // the build runs either way: a broken page on main shows as a red run
    expect($jobs['build'])->not->toHaveKey('if')
        ->and($jobs['build'])->not->toHaveKey('needs')
        ->and(implode("\n", $runs($jobs['build'])))->toContain('pnpm --dir docs build');
});

it('publishes the docs at werkbuch.dev from the root', function () use ($runs) {
    $text = RepoFiles::text('.github/workflows/docs.yml');
    $build = RepoFiles::yaml('.github/workflows/docs.yml')['jobs']['build'];
    $env = collect($build['steps'])->first(fn (array $step): bool => str_contains((string) ($step['run'] ?? ''), 'pnpm --dir docs build'))['env'];

    expect($env)->toBe(['DOCS_BASE' => '/', 'DOCS_URL' => 'https://werkbuch.dev'])
        ->and($text)->not->toContain('vars.')
        ->and($build['steps'][0]['with']['fetch-depth'])->toBe(0);

    // the build checks what makes the domain and the search engines work
    $checks = implode("\n", $runs($build));
    expect($checks)->toContain('grep -qx werkbuch.dev docs/.vitepress/dist/CNAME')
        ->toContain('test -f docs/.vitepress/dist/sitemap.xml');

    // the CI job still builds below a sub-path, so a copy there keeps working
    $ci = RepoFiles::yaml('.github/workflows/tests.yml')['jobs']['docs'];
    expect(collect($ci['steps'])->first(fn (array $step): bool => ($step['run'] ?? '') === 'pnpm --dir docs build')['env']['DOCS_BASE'])->toBe('/werkbuch/');
});
