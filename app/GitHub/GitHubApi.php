<?php

namespace App\GitHub;

use App\Domain\GitHub\CiJob;
use App\Models\GitHubApp;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * The calls werkbuch makes to the REST API of GitHub (spec 11.3), over Laravel's HTTP client: no state, no database.
 * Every call has the timeout of `werkbuch.github.timeout` (the conversion of a manifest its own, A720); a refusal or no answer is GitHubUnavailable (`github`) with
 * path and status, never a body. Lists are read in pages of 100 to their end; one that does not end within
 * `MAX_PAGES` or holds fewer rows than its `total_count` is GitHubUnavailable as well: a sync never takes part of a
 * list for all of it (a repo would look gone).
 */
final class GitHubApi
{
    public const API_VERSION = '2022-11-28';

    public const MAX_PAGES = 100;

    /**
     * Exchanges the temporary code of the manifest flow for the app (spec 10.2): `id`, `slug`, `name`, `owner`,
     * `html_url`, `client_id`, `pem`, `webhook_secret`, `permissions`, `events` (and a client secret werkbuch drops). It
     * waits `werkbuch.github.manifest_timeout` (A720): GitHub creates the app meanwhile and ends a request itself after
     * 10 s, so werkbuch hears GitHub's own answer instead of giving up at the same moment.
     *
     * @return array<string, mixed>
     */
    public static function convertManifest(string $code): array
    {
        return self::json(self::send(fn (PendingRequest $http) => $http->post('/app-manifests/'.rawurlencode($code).'/conversions'), 'conversions',
            (int) config('werkbuch.github.manifest_timeout')));
    }

    /**
     * The installations of the app.
     *
     * @return list<array<string, mixed>>
     */
    public static function installations(GitHubApp $app): array
    {
        return self::pages(fn (int $page) => self::send(fn (PendingRequest $http) => $http->withToken(AppJwt::for($app, time()))
            ->get('/app/installations', ['per_page' => 100, 'page' => $page]), 'installations'), null);
    }

    /**
     * An installation token (spec 11.3): valid an hour, limited to the repos and permissions given (all of the
     * installation without them).
     *
     * @param  list<int>|null  $repositoryIds
     * @param  array<string, string>|null  $permissions
     * @return array{token: string, expires_at: string}
     */
    public static function accessToken(GitHubApp $app, int $installationId, ?array $repositoryIds, ?array $permissions): array
    {
        $body = array_filter(['repository_ids' => $repositoryIds, 'permissions' => $permissions], fn ($value) => $value !== null);
        $answer = self::json(self::send(fn (PendingRequest $http) => $http->withToken(AppJwt::for($app, time()))
            ->post('/app/installations/'.$installationId.'/access_tokens', $body), 'access_tokens'));

        if (! is_string($answer['token'] ?? null) || ! is_string($answer['expires_at'] ?? null)) {
            throw new GitHubUnavailable(GitHubUnavailable::GITHUB, 'GitHub answered access_tokens without a token.', GitHubUnavailable::MALFORMED);
        }

        return ['token' => $answer['token'], 'expires_at' => $answer['expires_at']];
    }

    /**
     * The repos an installation token reaches.
     *
     * @return list<array<string, mixed>>
     */
    public static function repositories(string $token): array
    {
        return self::pages(fn (int $page) => self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->get('/installation/repositories', ['per_page' => 100, 'page' => $page]), 'installation/repositories'), 'repositories');
    }

    /**
     * The active rules of a branch (rulesets of the repo and its organization).
     *
     * @return list<array<string, mixed>>
     */
    public static function branchRules(string $token, string $fullName, string $branch): array
    {
        return self::pages(fn (int $page) => self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->get('/repos/'.self::repoPath($fullName).'/rules/branches/'.rawurlencode($branch), ['per_page' => 100, 'page' => $page]), 'rules/branches'), null);
    }

    /**
     * Writes a comment at a PR (an issue comment) and answers its ID.
     */
    public static function createComment(string $token, string $fullName, int $number, string $body): int
    {
        $answer = self::json(self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->post('/repos/'.self::repoPath($fullName).'/issues/'.$number.'/comments', ['body' => $body]), 'issues/comments'));

        if (! is_int($answer['id'] ?? null)) {
            throw new GitHubUnavailable(GitHubUnavailable::GITHUB, 'GitHub answered issues/comments without an id.', GitHubUnavailable::MALFORMED);
        }

        return $answer['id'];
    }

    /**
     * Changes the text of a comment werkbuch wrote.
     */
    public static function updateComment(string $token, string $fullName, int $commentId, string $body): void
    {
        self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->patch('/repos/'.self::repoPath($fullName).'/issues/comments/'.$commentId, ['body' => $body]), 'issues/comments');
    }

    /**
     * A pull request as GitHub has it now: its state, its head, whether it can be merged (`mergeable` is `null` while
     * GitHub still computes it) and its node ID (for GraphQL).
     *
     * @return array<array-key, mixed>
     */
    public static function pullRequest(string $token, string $fullName, int $number): array
    {
        return self::json(self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->get('/repos/'.self::repoPath($fullName).'/pulls/'.$number), 'pulls'));
    }

    /**
     * Merges a pull request at its head commit (GitHub refuses with 409 when the head moved, with 405 when it cannot
     * merge) and answers the commit of the merge.
     */
    public static function mergePullRequest(string $token, string $fullName, int $number, string $sha, string $method): string
    {
        $answer = self::json(self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->put('/repos/'.self::repoPath($fullName).'/pulls/'.$number.'/merge', ['sha' => $sha, 'merge_method' => $method]), 'pulls/merge'));

        if (! is_string($answer['sha'] ?? null)) {
            throw new GitHubUnavailable(GitHubUnavailable::GITHUB, 'GitHub answered pulls/merge without a sha.', GitHubUnavailable::MALFORMED);
        }

        return $answer['sha'];
    }

    /**
     * Merges a branch or commit (`head`) into a branch (`base`) as a merge commit and answers its sha and its first parent
     * (the tip of `base` it was made on), null when `base` has `head` already (204); a conflict is refused with 409. Without
     * a message GitHub writes its own.
     *
     * @return array{sha: string, parent: string|null}|null
     */
    public static function mergeInto(string $token, string $fullName, string $base, string $head, ?string $message = null): ?array
    {
        $response = self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->post('/repos/'.self::repoPath($fullName).'/merges', ['base' => $base, 'head' => $head, ...($message === null ? [] : ['commit_message' => $message])]), 'merges');
        if ($response->status() === 204) {
            return null;
        }

        $commit = self::json($response);
        $parent = is_array($commit['parents'][0] ?? null) ? ($commit['parents'][0]['sha'] ?? null) : null;

        return is_string($commit['sha'] ?? null) ? ['sha' => $commit['sha'], 'parent' => is_string($parent) ? $parent : null]
            : throw new GitHubUnavailable(GitHubUnavailable::GITHUB, 'GitHub answered merges without a sha.', GitHubUnavailable::MALFORMED);
    }

    /** Writes a review of a pull request at a commit: `APPROVE` or `COMMENT` (never `REQUEST_CHANGES`, spec 7.1). */
    public static function createReview(string $token, string $fullName, int $number, string $sha, string $event, string $body): void
    {
        self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->post('/repos/'.self::repoPath($fullName).'/pulls/'.$number.'/reviews', ['commit_id' => $sha, 'event' => $event, 'body' => $body]), 'pulls/reviews');
    }

    /**
     * The check runs of a commit (A591: what came before werkbuch knew the commit as the head of a PR).
     *
     * @return list<array<string, mixed>>
     */
    public static function checkRuns(string $token, string $fullName, string $sha): array
    {
        return self::pages(fn (int $page) => self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->get('/repos/'.self::repoPath($fullName).'/commits/'.rawurlencode($sha).'/check-runs', ['per_page' => 100, 'page' => $page]), 'check-runs'), 'check_runs');
    }

    /**
     * The workflow runs of GitHub Actions at a commit (A608): a run that waits (concurrency, an environment to approve)
     * has no check run yet.
     *
     * @return list<array<string, mixed>>
     */
    public static function workflowRuns(string $token, string $fullName, string $sha): array
    {
        return self::pages(fn (int $page) => self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->get('/repos/'.self::repoPath($fullName).'/actions/runs', ['head_sha' => $sha, 'per_page' => 100, 'page' => $page]), 'actions/runs'), 'workflow_runs');
    }

    /**
     * A job of GitHub Actions (WEBU-256); its ID is the one of its check run.
     *
     * @return array<array-key, mixed>
     */
    public static function job(string $token, string $fullName, int $jobId): array
    {
        return self::json(self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->get('/repos/'.self::repoPath($fullName).'/actions/jobs/'.$jobId), 'actions/jobs'));
    }

    /**
     * The end of the log of a job (WEBU-256) and the size of the whole log. GitHub answers with an address of the plain
     * text, signed for a minute: werkbuch fetches it without the token (another host) and streams it, keeping only the
     * last `$max` bytes, so a log of any size never sits in memory whole.
     *
     * @return array{text: string, truncated: bool, bytes: int}
     */
    public static function jobLog(string $token, string $fullName, int $jobId, int $max): array
    {
        $answer = self::send(fn (PendingRequest $http) => $http->withToken($token)->withoutRedirecting()
            ->get('/repos/'.self::repoPath($fullName).'/actions/jobs/'.$jobId.'/logs'), 'actions/jobs/logs');
        $location = $answer->header('Location');
        if (! $answer->redirect() || ! str_starts_with($location, 'https://')) {
            throw new GitHubUnavailable(GitHubUnavailable::GITHUB, 'GitHub answered actions/jobs/logs without an address.', GitHubUnavailable::MALFORMED);
        }

        $download = self::send(fn () => Http::timeout((int) config('werkbuch.github.timeout'))->connectTimeout(5)->withOptions(['stream' => true])->get($location), 'the log of a job');
        $body = $download->toPsrResponse()->getBody();
        $kept = '';
        $bytes = 0;
        try {
            while (! $body->eof()) {
                $chunk = $body->read(65_536);
                $bytes += strlen($chunk);
                // one byte more than the end: CiJob::tail sees that the log was cut and whether the cut starts a line
                $kept = substr($kept.$chunk, -($max + 1));
            }
        } catch (RuntimeException) {
            throw new GitHubUnavailable(GitHubUnavailable::GITHUB, 'GitHub broke off the log of a job.');
        }

        return [...CiJob::tail($kept, $max), 'bytes' => $bytes];
    }

    /**
     * A workflow run of GitHub Actions: its workflow, branch, commit, attempt, status and conclusion.
     *
     * @return array<array-key, mixed>
     */
    public static function workflowRun(string $token, string $fullName, int $runId): array
    {
        return self::json(self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->get('/repos/'.self::repoPath($fullName).'/actions/runs/'.$runId), 'actions/runs'));
    }

    /**
     * The newest runs of a workflow at a branch, newest first: one page of `$count` (WEBU-256, the history of a job).
     *
     * @return list<array<string, mixed>>
     */
    public static function workflowRunsAt(string $token, string $fullName, int $workflowId, string $branch, int $count): array
    {
        $runs = self::json(self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->get('/repos/'.self::repoPath($fullName).'/actions/workflows/'.$workflowId.'/runs', ['branch' => $branch, 'per_page' => $count]), 'actions/workflows/runs'))['workflow_runs'] ?? [];

        /** @var list<array<string, mixed>> */
        return is_array($runs) ? array_values(array_filter($runs, 'is_array')) : [];
    }

    /**
     * The jobs of a workflow run, of every attempt (`filter=all`).
     *
     * @return list<array<string, mixed>>
     */
    public static function runJobs(string $token, string $fullName, int $runId): array
    {
        return self::pages(fn (int $page) => self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->get('/repos/'.self::repoPath($fullName).'/actions/runs/'.$runId.'/jobs', ['filter' => 'all', 'per_page' => 100, 'page' => $page]), 'actions/runs/jobs'), 'jobs');
    }

    /**
     * The names of the secrets and of the variables of an environment (WEBU-327): GitHub never answers the value of a
     * secret, but does the value of a variable, so only the names leave here.
     *
     * @return array{secrets: list<string>, variables: list<string>}
     */
    public static function environmentKeys(string $token, string $fullName, string $environment): array
    {
        $path = '/repos/'.self::repoPath($fullName).'/environments/'.rawurlencode($environment);
        // GitHub gives at most 30 variables a page, 100 secrets
        $names = fn (string $kind, int $size): array => array_values(array_filter(array_column(self::pages(fn (int $page) => self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->get($path.'/'.$kind, ['per_page' => $size, 'page' => $page]), 'environments/'.$kind), $kind, size: $size), 'name'), 'is_string'));

        return ['secrets' => $names('secrets', 100), 'variables' => $names('variables', 30)];
    }

    /** Starts the failed jobs of a workflow run again, as a new attempt of the run (needs `actions: write`). */
    public static function rerunFailedJobs(string $token, string $fullName, int $runId): void
    {
        self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->post('/repos/'.self::repoPath($fullName).'/actions/runs/'.$runId.'/rerun-failed-jobs'), 'actions/runs/rerun-failed-jobs');
    }

    /**
     * The commit statuses of a commit, the latest per context (A608: CI that reports through the status API).
     *
     * @return list<array<string, mixed>>
     */
    public static function statuses(string $token, string $fullName, string $sha): array
    {
        return self::pages(fn (int $page) => self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->get('/repos/'.self::repoPath($fullName).'/commits/'.rawurlencode($sha).'/status', ['per_page' => 100, 'page' => $page]), 'commits/status'), 'statuses');
    }

    /**
     * The bodies of the reviews of a pull request, or of the comments at it (`issues/{n}/comments`): to find what
     * werkbuch posted already.
     *
     * @return list<string>
     */
    public static function bodies(string $token, string $fullName, int $number, bool $reviews): array
    {
        $path = '/repos/'.self::repoPath($fullName).($reviews ? '/pulls/'.$number.'/reviews' : '/issues/'.$number.'/comments');
        $rows = self::pages(fn (int $page) => self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->get($path, ['per_page' => 100, 'page' => $page]), $reviews ? 'pulls/reviews' : 'issues/comments'), null);

        return array_map(fn (array $row) => is_string($row['body'] ?? null) ? $row['body'] : '', $rows);
    }

    /** Marks a draft pull request ready for review (only GraphQL can). */
    public static function markReady(string $token, string $nodeId): void
    {
        $answer = self::json(self::send(fn (PendingRequest $http) => $http->withToken($token)->post('/graphql', [
            'query' => 'mutation($id: ID!) { markPullRequestReadyForReview(input: {pullRequestId: $id}) { pullRequest { isDraft } } }',
            'variables' => ['id' => $nodeId],
        ]), 'graphql'));

        if (isset($answer['errors'])) {
            // only the types of the errors (FORBIDDEN, NOT_FOUND …), never their text: the message names no body
            $types = is_array($answer['errors']) ? array_filter(array_map(fn ($error) => is_array($error) && is_string($error['type'] ?? null)
                && preg_match('/^[A-Z_]{1,40}$/', $error['type']) === 1 ? $error['type'] : null, $answer['errors'])) : [];
            throw new GitHubUnavailable(GitHubUnavailable::GITHUB, 'GitHub refused markPullRequestReadyForReview'.($types === [] ? '' : ': '.implode(', ', array_unique($types))).'.', GitHubUnavailable::MALFORMED);
        }
    }

    /**
     * The pull request whose merge made a commit (WEBU-221: where red CI on the base branch came from), null when the
     * commit came without one.
     *
     * @return array{number: int, url: string}|null
     */
    public static function mergedPullOf(string $token, string $fullName, string $sha): ?array
    {
        $pulls = self::json(self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->get('/repos/'.self::repoPath($fullName).'/commits/'.rawurlencode($sha).'/pulls', ['per_page' => 100]), 'commits/pulls'));
        foreach ($pulls as $pull) {
            if (is_array($pull) && ($pull['merge_commit_sha'] ?? null) === $sha && is_int($pull['number'] ?? null) && is_string($pull['html_url'] ?? null)) {
                return ['number' => $pull['number'], 'url' => $pull['html_url']];
            }
        }

        return null;
    }

    /** The head commit of a branch, null when the repo has no such branch (404). */
    public static function branchSha(string $token, string $fullName, string $branch): ?string
    {
        try {
            $answer = self::json(self::send(fn (PendingRequest $http) => $http->withToken($token)
                ->get('/repos/'.self::repoPath($fullName).'/git/ref/heads/'.self::branchPath($branch)), 'git/ref'));
        } catch (GitHubUnavailable $e) {
            if ($e->status === 404) {
                return null;
            }
            throw $e;
        }

        $sha = is_array($answer['object'] ?? null) ? ($answer['object']['sha'] ?? null) : null;

        return is_string($sha) ? $sha : throw new GitHubUnavailable(GitHubUnavailable::GITHUB, 'GitHub answered git/ref without a sha.', GitHubUnavailable::MALFORMED);
    }

    /**
     * The tags of a repo with the commit each names (release tickets, A816): `GET /tags` answers the commit itself, an
     * annotated tag resolved to the commit it tags.
     *
     * @return array<string, string> name → commit
     */
    public static function tags(string $token, string $fullName): array
    {
        $rows = self::pages(fn (int $page) => self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->get('/repos/'.self::repoPath($fullName).'/tags', ['per_page' => 100, 'page' => $page]), 'tags'), null);
        $tags = [];
        foreach ($rows as $row) {
            $sha = is_array($row['commit'] ?? null) ? ($row['commit']['sha'] ?? null) : null;
            if (! is_string($row['name'] ?? null) || ! is_string($sha)) {
                throw new GitHubUnavailable(GitHubUnavailable::GITHUB, 'GitHub answered tags without a name or commit.', GitHubUnavailable::MALFORMED);
            }
            $tags[$row['name']] = $sha;
        }

        return $tags;
    }

    /**
     * The commits of `head` that `base` lacks (`base...head`, from their merge base), with their messages, all of them
     * over every page: fewer than `total_commits` is GitHubUnavailable, never a shorter list. A base GitHub does not
     * know is 404.
     *
     * @return list<array{sha: string, message: string}>
     */
    public static function compare(string $token, string $fullName, string $base, string $head): array
    {
        $path = '/repos/'.self::repoPath($fullName).'/compare/'.rawurlencode($base).'...'.rawurlencode($head);
        $rows = self::pages(fn (int $page) => self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->get($path, ['per_page' => 100, 'page' => $page]), 'compare'), 'commits', 'total_commits');

        return array_map(function (array $row): array {
            $message = is_array($row['commit'] ?? null) ? ($row['commit']['message'] ?? null) : null;

            return is_string($row['sha'] ?? null) && is_string($message) ? ['sha' => $row['sha'], 'message' => $message]
                : throw new GitHubUnavailable(GitHubUnavailable::GITHUB, 'GitHub answered compare without a sha or message.', GitHubUnavailable::MALFORMED);
        }, $rows);
    }

    /** Creates a branch at a commit (GitHub answers 422 when it exists). */
    public static function createBranch(string $token, string $fullName, string $branch, string $sha): void
    {
        self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->post('/repos/'.self::repoPath($fullName).'/git/refs', ['ref' => 'refs/heads/'.$branch, 'sha' => $sha]), 'git/refs');
    }

    /** Creates a lightweight tag at a commit (an approved release, WEBU-264; GitHub answers 422 when it exists or a ruleset forbids it). */
    public static function createTag(string $token, string $fullName, string $tag, string $sha): void
    {
        self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->post('/repos/'.self::repoPath($fullName).'/git/refs', ['ref' => 'refs/tags/'.$tag, 'sha' => $sha]), 'git/refs');
    }

    /**
     * Opens a pull request (as a draft or not) and answers it; GitHub refuses with 422 when the head has no commit
     * the base lacks, or a PR of that head is open already.
     *
     * @return array<array-key, mixed>
     */
    public static function createPullRequest(string $token, string $fullName, string $head, string $base, string $title, string $body, bool $draft): array
    {
        return self::json(self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->post('/repos/'.self::repoPath($fullName).'/pulls', ['head' => $head, 'base' => $base, 'title' => $title, 'body' => $body, 'draft' => $draft]), 'pulls'));
    }

    /** Changes the base branch of a pull request (a child PR of an epic opened into the wrong one, WEBU-71). */
    public static function retarget(string $token, string $fullName, int $number, string $base): void
    {
        self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->patch('/repos/'.self::repoPath($fullName).'/pulls/'.$number, ['base' => $base]), 'pulls');
    }

    /** The number of the open pull request of a branch of the repo, null when none is open. */
    public static function openPullOf(string $token, string $fullName, string $branch): ?int
    {
        $rows = self::json(self::send(fn (PendingRequest $http) => $http->withToken($token)
            ->get('/repos/'.self::repoPath($fullName).'/pulls', ['head' => Str::before($fullName, '/').':'.$branch, 'state' => 'open', 'per_page' => 1]), 'pulls'));
        $first = $rows[0] ?? null;

        return is_array($first) && is_int($first['number'] ?? null) ? $first['number'] : null;
    }

    /** Deletes a branch (after a merge). */
    public static function deleteBranch(string $token, string $fullName, string $branch): void
    {
        $path = '/repos/'.self::repoPath($fullName).'/git/refs/heads/'.self::branchPath($branch);
        // `send` with the method by name: ArchTest reads a call of the HTTP helper named after DELETE as a write of a model
        self::send(fn (PendingRequest $http) => $http->withToken($token)->send('DELETE', $path), 'git/refs');
    }

    /** A branch as a path: each part encoded, the slashes kept. */
    private static function branchPath(string $branch): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $branch)));
    }

    /** `owner/name` with both parts encoded, never a path of its own. */
    private static function repoPath(string $fullName): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $fullName, 2)));
    }

    /**
     * @param  callable(int): Response  $page
     * @return list<array<string, mixed>>
     */
    private static function pages(callable $page, ?string $key, string $count = 'total_count', int $size = 100): array
    {
        $all = [];
        $total = null;
        for ($number = 1; $number <= self::MAX_PAGES; $number++) {
            $data = self::json($page($number));
            $rows = $key === null ? $data : ($data[$key] ?? []);
            $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
            $total = $key !== null && is_int($data[$count] ?? null) ? $data[$count] : $total;
            array_push($all, ...$rows);
            if (count($rows) < $size) {
                if ($total !== null && count($all) < $total) {
                    throw new GitHubUnavailable(GitHubUnavailable::GITHUB, "GitHub answered {$total} rows of {$key} but gave ".count($all).'.', GitHubUnavailable::MALFORMED);
                }

                /** @var list<array<string, mixed>> $all */
                return $all;
            }
        }

        throw new GitHubUnavailable(GitHubUnavailable::GITHUB, 'GitHub answered more than '.self::MAX_PAGES.' pages.', GitHubUnavailable::MALFORMED);
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     * @param  int|null  $timeout  seconds; by default `werkbuch.github.timeout`
     */
    private static function send(callable $call, string $what, ?int $timeout = null): Response
    {
        $http = Http::baseUrl((string) config('werkbuch.github.api_url'))
            ->timeout($timeout ?? (int) config('werkbuch.github.timeout'))
            ->connectTimeout(5)
            ->withHeaders(['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => self::API_VERSION, 'User-Agent' => 'werkbuch/'.config('werkbuch.version')])
            ->withRequestMiddleware(self::noEmptyArray(...));

        try {
            $response = $call($http);
        } catch (ConnectionException) {
            throw new GitHubUnavailable(GitHubUnavailable::GITHUB, "GitHub did not answer {$what}.");
        }

        // a redirect only comes back to a call that asked not to follow it (the log of a job)
        if (! $response->successful() && ! $response->redirect()) {
            throw new GitHubUnavailable(GitHubUnavailable::GITHUB, "GitHub refused {$what} with {$response->status()}.", $response->status());
        }

        return $response;
    }

    /**
     * A write without data goes as `{}` (WEBU-34): Laravel encodes the empty data of `post($url)` as the JSON `[]`, and
     * GitHub refuses an array where it reads an object with 422 ("[] is not a null or object"). Every call to GitHub
     * passes here, so none sends `[]`.
     */
    private static function noEmptyArray(RequestInterface $request): RequestInterface
    {
        return (string) $request->getBody() === '[]' ? $request->withBody(Utils::streamFor('{}')) : $request;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function json(Response $response): array
    {
        $data = $response->json();

        return is_array($data) ? $data : [];
    }
}
