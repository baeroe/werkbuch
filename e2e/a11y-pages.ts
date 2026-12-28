/*
 * The pages axe checks (e2e/tests/a11y.spec.ts, A441, K15): every page of the app (every file under resources/js/pages,
 * `page`) at least once in its start view, then the states of the screens (`state`: a dialog, a menu, a layout) and every
 * section of the settings, all in both projects (contrast light and dark). The data are those of the E2eSeeder (the
 * demo of Feldwerk, organization language English); `path` gets the ids that only the API knows (`A11yIds`, resolved
 * once per project by the spec). Guest pages run without a session. A state that creates data names them `E2E …` and
 * takes them away again in `cleanup`.
 *
 * scripts/a11y-pages.test.mjs reads this file as text: write the values of `page` and `name` as string literals.
 */

import { expect, type Locator, type Page } from '@playwright/test';
import { api, artisanEval, createE2eManager, createE2eProject, createE2eRunnerRow, createItem, login, PEOPLE, pngBytes, pressMod, redeemRunnerCode, removeE2eProject, removeE2eRunner, removeE2eWebhook, runId, tr, uploadViaApi, variant } from './helpers';

/** What a path needs from the data of the run (A11Y ids, resolved over the API by the spec). */
export type A11yIds = {
  /** A team view of the demo. */
  view: string;
  /** A wiki page of WEB that has versions (“Seitenstruktur”). */
  wikiPage: string;
  /** A template of WEB with a schedule. */
  template: string;
  /** A fresh invitation link, only for an entry with `invites` (empty for the others). */
  invitation: string;
};

export type A11yEntry = {
  /** The title of the test; unique. */
  name: string;
  /** The page file under resources/js/pages that renders, without `.tsx`. */
  page: string;
  path: (ids: A11yIds) => string;
  /** What to do on the page before axe looks: open a dialog, a menu, a layout. */
  state?: (page: Page) => Promise<void>;
  /** What the state created, taken away after axe looked (also when it failed). */
  cleanup?: (page: Page) => Promise<void>;
  /** Before the visit, in the context of the page: half a sign-in for the second factor. */
  before?: (page: Page) => Promise<void>;
  /** Without a session. */
  guest?: boolean;
  /** The status the page, or a call its state makes, answers with when it is no 200 (the browser reports it as a console error). */
  status?: 403 | 404 | 422;
  /** Signed in as this person of the demo instead of Erik Ende (`signedInContext`): Lene is no org admin (WEBU-247). */
  person?: 'mara' | 'lene';
  /** The path of a section of a settings screen: the spec checks that its link in the list of sections is current. */
  section?: string;
  /** Visits a fresh invitation link (`ids.invitation`), which the spec makes before and takes away after the test. */
  invites?: true;
};

const en = (key: string, params?: Record<string, string | number>) => tr('en', key, params);

/**
 * The name of what a state creates: `E2E <variant> <run> a11y`. Its `cleanup` takes it away; should that fail, the
 * E2eSeeder removes a webhook of that name before the next run, a token stays with Erik (the seeder keeps tokens).
 */
const e2eName = () => `E2E ${variant()} ${runId()} a11y`;

/** A section of a settings screen as an entry; `name` without a third argument: `<kind> settings: <slug>`. */
function settings(kind: 'organization' | 'personal' | 'project', slug: string, name = `${kind} settings: ${slug}`): A11yEntry {
  const page = { organization: 'Settings/Organization', personal: 'Settings/Personal', project: 'Projects/Settings' }[kind];
  const path = { organization: `/settings/${slug}`, personal: `/me/${slug}`, project: `/projects/WEB/settings/${slug}` }[kind];
  return { name, page, path: () => path, section: path };
}

/** Presses Enter on `target` (the files beside the specs stay without the mouse, scripts/keyboard-flows.test.mjs). */
async function press(page: Page, target: Locator, key = 'Enter'): Promise<void> {
  await target.focus();
  await page.keyboard.press(key);
}

/** Presses `key` on a list once its first row is there (the keys of the list need a row for the cursor). */
async function onList(page: Page, ...keys: string[]): Promise<void> {
  await expect(page.locator('[data-nav-target]').first()).toBeVisible();
  for (const key of keys) await page.keyboard.press(key);
}

/** The name of a skill of the a11y states: `a11y-<variant>-<run>-<what>`. */
const a11ySkill = (what: string) => `a11y-${variant()}-${runId()}-${what}`.toLowerCase();

/** An active skill in version 2 with an open proposal, one switched off, and a proposed new one (by the org admin). */
async function a11ySkills(page: Page): Promise<void> {
  const create = async (what: string, active: boolean) => {
    const response = await api(page, 'POST', '/api/v1/skills', { name: a11ySkill(what), description: 'When you write release notes.', body: '# Release notes\n\nNewest first.', active });
    expect(response.status(), await response.text()).toBe(201);
    return ((await response.json()) as { data: { id: string } }).data.id;
  };
  const notes = await create('notes', true);
  await create('off', false);
  expect((await api(page, 'PATCH', `/api/v1/skills/${notes}`, { body: '# Release notes\n\nNewest first, with the date.' })).status()).toBe(200);
  const proposal = { description: 'When you write release notes or a changelog.', body: 'Newest first, with the date and the version.', reason: 'Built it twice by hand.' };
  expect((await api(page, 'POST', '/api/v1/skill-proposals', { ...proposal, skill_id: notes })).status()).toBe(201);
  expect((await api(page, 'POST', '/api/v1/skill-proposals', { ...proposal, name: a11ySkill('new') })).status()).toBe(201);
}

async function removeA11ySkills(page: Page): Promise<void> {
  const proposals = await api(page, 'GET', '/api/v1/skill-proposals?filter[status]=open&per_page=100');
  for (const entry of ((await proposals.json()) as { data: { id: string; name: string }[] }).data.filter((one) => one.name.startsWith(a11ySkill('')))) {
    await api(page, 'POST', `/api/v1/skill-proposals/${entry.id}/reject`, { reason: 'a11y' });
  }
  const skills = await api(page, 'GET', '/api/v1/skills?per_page=100');
  for (const entry of ((await skills.json()) as { data: { id: string; name: string }[] }).data.filter((one) => one.name.startsWith(a11ySkill('')))) {
    expect((await api(page, 'DELETE', `/api/v1/skills/${entry.id}`)).status()).toBe(204);
  }
}

/** The project of the deferred states (WEBU-141): one item deferred until a day far ahead. */
let deferredProject: string | null = null;

async function a11yDeferred(page: Page): Promise<{ identifier: string; key: string }> {
  const project = await createE2eProject(page, e2eName());
  deferredProject = project.identifier;
  const { key } = await createItem(page, { project_id: project.id, title: 'Waiting for the budget' });
  await api(page, 'PATCH', `/api/v1/work-items/${key}`, { deferred_until: '2099-04-01' });
  return { identifier: project.identifier, key };
}

async function removeA11yDeferred(page: Page): Promise<void> {
  if (deferredProject !== null) await removeE2eProject(page, deferredProject);
  deferredProject = null;
}

/** The project of the question states (WEBU-247). */
let questionsProject: string | null = null;

/** An item of a project of its own with a question to the e2e person; `answered` answers it over the API. */
async function a11yQuestion(page: Page, answered: boolean): Promise<string> {
  const project = await createE2eProject(page, e2eName());
  questionsProject = project.identifier;
  const { key } = await createItem(page, { project_id: project.id, title: 'Newsletter block' });
  const me = ((await (await api(page, 'GET', '/api/v1/me')).json()) as { data: { id: string } }).data.id;
  const asked = await api(page, 'POST', `/api/v1/work-items/${key}/questions`, {
    addressee_id: me,
    summary: 'Should the newsletter block go on the start page?',
    background: 'The customer asked for it in the **last meeting**.',
    options: [{ id: 'yes', label: 'Ship it' }, { id: 'no', label: 'Not yet' }],
    input: { kind: 'text', label: 'Something else' },
  });
  expect(asked.status()).toBe(201);
  if (answered) {
    const { data } = (await asked.json()) as { data: { id: string } };
    expect((await api(page, 'POST', `/api/v1/questions/${data.id}/answer`, { option_id: 'no', note: 'After the launch' })).status()).toBe(200);
  }
  return key;
}

async function removeA11yQuestion(page: Page): Promise<void> {
  if (skillProposal !== null) expect([200, 409]).toContain((await api(page, 'POST', `/api/v1/skill-proposals/${skillProposal}/reject`, { reason: 'a11y' })).status());
  skillProposal = null;
  if (questionsProject !== null) await removeE2eProject(page, questionsProject);
  questionsProject = null;
}

/** The skill proposal of the skill question state (WEBU-311), rejected in its clean-up. */
let skillProposal: string | null = null;

/** A question to the e2e person (an org admin) that approves a proposal of hers in her version or rejects it; returns the item. */
async function a11ySkillQuestion(page: Page): Promise<string> {
  const project = await createE2eProject(page, e2eName());
  questionsProject = project.identifier;
  const { key } = await createItem(page, { project_id: project.id, title: 'Check skill proposal' });
  const me = ((await (await api(page, 'GET', '/api/v1/me')).json()) as { data: { id: string } }).data.id;
  const proposed = await api(page, 'POST', '/api/v1/skill-proposals', { name: e2eName().toLowerCase().replace(/[^a-z0-9-]/g, '-'), description: 'Before a release.', body: '1. Read the changelog.', reason: 'Done by hand twice.' });
  expect(proposed.status(), await proposed.text()).toBe(201);
  skillProposal = ((await proposed.json()) as { data: { id: string } }).data.id;
  const asked = await api(page, 'POST', `/api/v1/work-items/${key}/questions`, {
    addressee_id: me,
    summary: 'Approve the release skill with a changed first step?',
    options: [
      { id: 'mine', label: 'Approve my version', action: 'approve_skill', proposal_id: skillProposal, project_ids: [project.identifier], description: 'Before a release.', body: '1. Read the changelog.\n2. Run the smoke test.' },
      { id: 'no', label: 'Reject', action: 'reject_skill', proposal_id: skillProposal, reason: 'Covered by release-notes.' },
    ],
  });
  expect(asked.status(), await asked.text()).toBe(201);
  return key;
}

/** The runner and the question of the dashboard state (WEBU-249), revoked and withdrawn in its clean-up. */
let dashboardRunner: string | null = null;
let dashboardQuestion: string | null = null;
/** The manager of the dashboard state (WEBU-261) and the bug its round filed in WEB, taken away in its clean-up. */
let dashboardManager: Awaited<ReturnType<typeof createE2eManager>> | null = null;
let dashboardBug: string | null = null;

/** The question Lene asked Mara at an open item of WEB (Lene can make no project of her own); withdrawn in the clean-up. */
let lenesQuestion: string | null = null;

/** The project of the variables state (WEBU-178). */
let variablesProject: string | null = null;

/** A project of the state with one stored variable; its agent settings are open. */
async function a11yVariables(page: Page): Promise<void> {
  const project = await createE2eProject(page, e2eName());
  variablesProject = project.identifier;
  const stored = await api(page, 'PUT', `/api/v1/projects/${project.id}/variables`, { variables: [{ name: 'STRIPE_TEST_KEY', value: 'sk_test_a11y_1234' }] });
  expect(stored.status(), await stored.text()).toBe(200);
  await page.goto(`/projects/${project.identifier}/settings/agents`);
}

async function removeA11yVariables(page: Page): Promise<void> {
  if (variablesProject !== null) await removeE2eProject(page, variablesProject);
  variablesProject = null;
}

/** A runner of a state (`E2E <variant> <run> a11y <what>`), written into the database; the list is read anew. */
async function a11yRunner(page: Page, what: string): Promise<{ id: string; name: string }> {
  const runner = createE2eRunnerRow(`a11y ${what}`);
  await page.reload();
  return runner;
}

/** Two runners with runs on items of a project of the state: one online that runs one, one offline that one waits for. */
async function a11yRunners(page: Page) {
  const project = await createE2eProject(page, e2eName());
  const item = await createItem(page, { project_id: project.id, title: 'E2E a11y run' });
  const waiting = await createItem(page, { project_id: project.id, title: 'E2E a11y waiting run' });
  const online = createE2eRunnerRow('a11y online', { runs: [{ itemId: item.id, status: 'running' }] });
  const offline = createE2eRunnerRow('a11y offline', { online: false, runs: [{ itemId: waiting.id, status: 'waiting' }] });
  await page.reload();
  return { online, offline, item };
}

/** Revokes the runners of the states and takes their project away (its runs go with it). */
async function removeA11yRunners(page: Page): Promise<void> {
  const runners = (await (await api(page, 'GET', '/api/v1/runners?per_page=100')).json()) as { data: { id: string; name: string }[] };
  for (const runner of runners.data.filter((entry) => entry.name.startsWith(e2eName()))) await removeE2eRunner(page, runner.id);
  const projects = (await (await api(page, 'GET', '/api/v1/projects?per_page=100&include_archived=1')).json()) as { data: { identifier: string; name: string }[] };
  for (const project of projects.data.filter((entry) => entry.name === e2eName())) await removeE2eProject(page, project.identifier);
}

/**
 * Three items of a project of the state with what agents do at them (WEBU-28), written into the database: one with a
 * running run (its log open), a review with findings and a pull request with red CI; one the brake took from the agent
 * (a failed run, started again from its line) with a merged pull request; one assigned to a bot that is no agent here, with
 * a run that waits for its offline runner; one whose run waits for its retry after a transient error (WEBU-96). The runner
 * is `E2E … a11y agents`; `removeA11yRunners` takes everything away.
 */
async function a11yAgentItems(page: Page): Promise<{ running: string; braked: string; refused: string; ci: string; retry: string }> {
  const project = await createE2eProject(page, e2eName());
  const running = await createItem(page, { project_id: project.id, title: 'E2E a11y running' });
  const braked = await createItem(page, { project_id: project.id, title: 'E2E a11y braked' });
  const refused = await createItem(page, { project_id: project.id, title: 'E2E a11y refused' });
  const ci = await createItem(page, { project_id: project.id, title: 'E2E a11y CI' });
  const retry = await createItem(page, { project_id: project.id, title: 'E2E a11y retry' });
  const runner = createE2eRunnerRow('a11y agents');
  const ids = JSON.stringify({ running: running.id, braked: braked.id, refused: refused.id, ci: ci.id, retry: retry.id, runner: runner.id });
  artisanEval(
    [
      `$p = json_decode('${ids}', true);`,
      "$kira = App\\Models\\User::query()->where('handle', 'kira')->firstOrFail();",
      "$item = fn ($id) => App\\Models\\WorkItem::query()->findOrFail($id);",
      "$thread = fn ($item, $more = []) => App\\Models\\AgentThread::query()->create(['bot_id' => $kira->id, 'project_id' => $item->project_id, 'work_item_id' => $item->id, 'runner_id' => $p['runner'], 'branch' => 'agent/a11y', 'base_branch' => 'main', 'status' => 'open', 'corrections' => 0, 'conflicts' => 0, ...$more]);",
      "$run = fn ($item, $thread, $more) => App\\Models\\AgentRun::query()->create(['type' => 'work', 'causes' => [['kind' => 'assigned']], 'status' => 'succeeded', 'bot_id' => $kira->id, 'cli' => 'claude', 'model' => 'sonnet', 'model_source' => 'bot', 'runner_id' => $p['runner'], 'project_id' => $item->project_id, 'work_item_id' => $item->id, 'thread_id' => $thread?->id, 'context' => [], 'attempt' => 1, 'started_at' => now()->subMinutes(20), 'finished_at' => now()->subMinutes(5), ...$more]);",
      "$link = fn ($item, $more) => App\\Models\\WorkItemLink::query()->create(['work_item_id' => $item->id, 'kind' => 'pull_request', 'repository_github_id' => 1, 'repository' => 'example/site', 'number' => 7, 'title' => 'E2E a11y pull request', 'url' => 'https://github.com/example/site/pull/7', 'state' => 'open', 'draft' => false, 'head_branch' => 'agent/a11y', 'base_branch' => 'main', 'head_sha' => str_repeat('a', 40), 'closes' => true, 'author' => 'jonas', 'thread_id' => null, 'review' => null, ...$more]);",
      // running, with a log, a review with findings and a PR with red CI
      "$a = $item($p['running']); App\\Models\\WorkItem::query()->whereKey($a->id)->update(['assignee_id' => $kira->id]); $ta = $thread($a);",
      "$review = $run($a, $ta, ['type' => 'review', 'result' => ['verdict' => 'changes', 'summary' => 'Two findings.'], 'created_at' => now()->subMinutes(30)]);",
      "$live = $run($a, $ta, ['status' => 'running', 'finished_at' => null, 'lease_expires_at' => now()->addHours(2), 'started_at' => now()->subMinutes(3), 'created_at' => now()->subMinutes(4)]);",
      "foreach (['Worktree ready', 'Read resources/js/banner.ts', '12 passed'] as $n => $text) App\\Models\\AgentRunEvent::query()->create(['run_id' => $live->id, 'attempt' => 1, 'kind' => ['system', 'tool', 'result'][$n], 'text' => $text, 'bytes' => strlen($text), 'at' => now()->subMinutes(3 - $n)]);",
      "$red = $link($a, ['review' => 'changes']);",
      "DB::table('work_item_link_checks')->insert(['id' => strtolower((string) Str::ulid()), 'work_item_link_id' => $red->id, 'kind' => 'check', 'check_run_id' => 1, 'name' => 'tests', 'app' => 'github-actions', 'status' => 'completed', 'conclusion' => 'failure', 'url' => null, 'head_sha' => str_repeat('a', 40), 'created_at' => now(), 'updated_at' => now()]);",
      // the brake: with the responsible person of Kira now, a failed run, a merged PR
      "$b = $item($p['braked']); App\\Models\\WorkItem::query()->whereKey($b->id)->update(['assignee_id' => $kira->owner_id]); $tb = $thread($b, ['status' => 'paused', 'pause_reason' => 'needs_person', 'corrections' => 3, 'pr_number' => 8]);",
      "$run($b, $tb, ['status' => 'failed', 'error' => 'The setup command failed.']);",
      "$link($b, ['number' => 8, 'state' => 'merged', 'review' => 'approve', 'merged_at' => now()]);",
      // a bot that is no agent here, a run waiting for its offline runner
      "$c = $item($p['refused']); App\\Models\\WorkItem::query()->whereKey($c->id)->update(['assignee_id' => $kira->id]);",
      "$run($c, null, ['causes' => [['kind' => 'pull_request', 'reason' => 'ci']], 'status' => 'waiting', 'waiting_reason' => 'runner_offline', 'started_at' => null, 'finished_at' => null]);",
      // the open PR of an open strand waits for its CI: one check done, one running (WEBU-78)
      "$d = $item($p['ci']); App\\Models\\WorkItem::query()->whereKey($d->id)->update(['assignee_id' => $kira->id]); $td = $thread($d, ['pr_number' => 9]); $run($d, $td, []);",
      "$wait = $link($d, ['number' => 9, 'thread_id' => $td->id, 'author' => 'werkbuch[bot]']);",
      "foreach ([['tests', 'completed', 'success'], ['e2e', 'in_progress', null]] as $n => [$name, $status, $conclusion]) DB::table('work_item_link_checks')->insert(['id' => strtolower((string) Str::ulid()), 'work_item_link_id' => $wait->id, 'kind' => 'check', 'check_run_id' => 10 + $n, 'name' => $name, 'app' => 'github-actions', 'status' => $status, 'conclusion' => $conclusion, 'url' => 'https://github.com/example/site/runs/'.(10 + $n), 'head_sha' => str_repeat('a', 40), 'created_at' => now(), 'updated_at' => now()]);",
      // a run that waits for its retry after a transient error (WEBU-96)
      "$e = $item($p['retry']); App\\Models\\WorkItem::query()->whereKey($e->id)->update(['assignee_id' => $kira->id]); $te = $thread($e);",
      "$run($e, $te, ['status' => 'waiting', 'waiting_reason' => 'retry', 'retries' => 1, 'retry_at' => now()->addHour(), 'error' => 'claude: API Error: 529 Overloaded', 'runner_id' => null, 'started_at' => null, 'finished_at' => null]);",
      "echo json_encode([$a->key, $b->key, $c->key, $d->key]), PHP_EOL;",
    ].join('\n'),
  );
  return { running: running.key, braked: braked.key, refused: refused.key, ci: ci.key, retry: retry.key };
}

/**
 * Two items whose agent put them on its step `blocked` (spec Agenten 7.2, 10): one waits for a blocker, one for an answer.
 * Its project has a workflow of its own with that step (`E2E … a11y waits`); `removeA11yWaits` takes everything away.
 */
async function a11yAgentWaits(page: Page): Promise<{ blocker: string; answer: string }> {
  const created = await api(page, 'POST', '/api/v1/workflows', {
    name: `${e2eName()} waits`,
    description: '',
    is_default: false,
    is_free: true,
    initial_state_id: 'a',
    states: [
      { id: 'a', name: 'Open', icon: 'circle', category: 'unstarted', position: 0 },
      { id: 'b', name: 'Doing', icon: 'half', category: 'started', position: 1 },
      { id: 'c', name: 'In review', icon: 'three-quarter', category: 'started', position: 2 },
      { id: 'w', name: 'Waiting', icon: 'half', category: 'started', position: 3 },
      { id: 'd', name: 'Done', icon: 'check', category: 'completed', position: 4 },
    ],
    transitions: [],
  });
  expect(created.status(), await created.text()).toBe(201);
  const project = await createE2eProject(page, e2eName(), { workflow: `${e2eName()} waits` });
  const blocker = await createItem(page, { project_id: project.id, title: 'E2E a11y waits for a blocker' });
  const answer = await createItem(page, { project_id: project.id, title: 'E2E a11y waits for an answer' });
  const open = await createItem(page, { project_id: project.id, title: 'E2E a11y the blocker' });
  const ids = JSON.stringify({ project: project.id, blocker: blocker.id, answer: answer.id, open: open.id });
  artisanEval(
    [
      `$p = json_decode('${ids}', true);`,
      "$kira = App\\Models\\User::query()->where('handle', 'kira')->firstOrFail();",
      "$workflow = App\\Models\\Workflow::query()->findOrFail(App\\Models\\Project::query()->findOrFail($p['project'])->workflow_id);",
      "$state = fn ($name) => $workflow->states()->where('name', $name)->value('id');",
      "$workflow->forceFill(['agent_states' => ['working' => $state('Doing'), 'review' => $state('In review'), 'merged' => $state('Done'), 'ready' => null, 'blocked' => $state('Waiting')]])->save();",
      "foreach (['blocker', 'answer'] as $what) {",
      "  $item = App\\Models\\WorkItem::query()->findOrFail($p[$what]);",
      "  App\\Models\\WorkItem::query()->whereKey($item->id)->update(['assignee_id' => $kira->id, 'state_id' => $state('Waiting')]);",
      "  $thread = App\\Models\\AgentThread::query()->create(['bot_id' => $kira->id, 'project_id' => $item->project_id, 'work_item_id' => $item->id, 'branch' => 'agent/a11y-'.$what, 'base_branch' => 'main', 'status' => 'open', 'corrections' => 0, 'conflicts' => 0]);",
      "  App\\Models\\AgentRun::query()->create(['type' => 'work', 'causes' => [['kind' => 'assigned']], 'status' => 'succeeded', 'bot_id' => $kira->id, 'cli' => 'claude', 'model' => 'sonnet', 'model_source' => 'bot', 'project_id' => $item->project_id, 'work_item_id' => $item->id, 'thread_id' => $thread->id, 'context' => [], 'attempt' => 1, 'started_at' => now()->subMinutes(20), 'finished_at' => now()->subMinutes(5)]);",
      '}',
      "$blocks = App\\Models\\RelationType::query()->where('built_in', 'blocks')->value('id');",
      "App\\Models\\WorkItemRelation::query()->create(['type_id' => $blocks, 'source_id' => $p['open'], 'target_id' => $p['blocker']]);",
      "echo 'ok', PHP_EOL;",
    ].join('\n'),
  );
  return { blocker: blocker.key, answer: answer.key };
}

/** Takes away what `a11yAgentWaits` made: its project, then its workflow. */
async function removeA11yWaits(page: Page): Promise<void> {
  await removeA11yRunners(page);
  const workflows = (await (await api(page, 'GET', '/api/v1/workflows?per_page=100')).json()) as { data: { id: string; name: string }[] };
  for (const workflow of workflows.data.filter((entry) => entry.name === `${e2eName()} waits`)) await api(page, 'DELETE', `/api/v1/workflows/${workflow.id}`);
}

/**
 * Two items whose strands GitHub stopped (WEBU-28): one in a project without a repo since GitHub was disconnected
 * (`Resume` waits for the repo), one in the project of `connectGitHub` whose guard names its run. Answers both keys;
 * `disconnectGitHub` and `removeA11yRunners` take everything away.
 */
async function a11yAgentGitHub(page: Page): Promise<{ github: string; guard: string }> {
  const guarded = await connectGitHub(page);
  const project = await createE2eProject(page, e2eName());
  const github = await createItem(page, { project_id: project.id, title: 'E2E a11y GitHub disconnected' });
  const guard = await createItem(page, { project_id: guarded, title: 'E2E a11y guard' });
  const ids = JSON.stringify({ github: github.id, guard: guard.id });
  artisanEval(
    [
      `$p = json_decode('${ids}', true);`,
      "$kira = App\\Models\\User::query()->where('handle', 'kira')->firstOrFail();",
      "foreach (['github', 'guard'] as $what) {",
      "  $item = App\\Models\\WorkItem::query()->findOrFail($p[$what]);",
      "  App\\Models\\WorkItem::query()->whereKey($item->id)->update(['assignee_id' => $kira->id]);",
      "  $thread = App\\Models\\AgentThread::query()->create(['bot_id' => $kira->id, 'project_id' => $item->project_id, 'work_item_id' => $item->id, 'branch' => 'agent/a11y-'.$what, 'base_branch' => 'main', 'status' => 'paused', 'pause_reason' => $what, 'pr_number' => 9, 'corrections' => 1, 'conflicts' => 0]);",
      "  $run = App\\Models\\AgentRun::query()->create(['type' => 'work', 'causes' => [['kind' => 'assigned']], 'status' => 'succeeded', 'bot_id' => $kira->id, 'cli' => 'claude', 'model' => 'sonnet', 'model_source' => 'bot', 'project_id' => $item->project_id, 'work_item_id' => $item->id, 'thread_id' => $thread->id, 'context' => [], 'attempt' => 1, 'started_at' => now()->subMinutes(20), 'finished_at' => now()->subMinutes(5)]);",
      "  if ($what === 'guard') App\\Models\\ProjectRepository::query()->where('project_id', $item->project_id)->update(['guard_runs' => json_encode([['run_id' => $run->id, 'item_id' => $item->id, 'bot_id' => $kira->id]])]);",
      '}',
      "echo 'ok', PHP_EOL;",
    ].join('\n'),
  );
  return { github: github.key, guard: guard.key };
}

export const A11Y_PAGES: readonly A11yEntry[] = [
  // without a session
  { name: 'sign-in', page: 'Auth/Login', guest: true, path: () => '/login' },
  { name: 'forgot password', page: 'Auth/ForgotPassword', guest: true, path: () => '/forgot-password' },
  {
    name: 'reset password',
    page: 'Auth/ResetPassword',
    guest: true,
    // the page shows the form for any token; only sending it checks the token
    path: () => `/reset-password/a11y-token?email=${encodeURIComponent(PEOPLE.reset[variant()].email)}`,
  },
  {
    name: 'second factor',
    page: 'Auth/TwoFactorChallenge',
    guest: true,
    path: () => '/two-factor-challenge',
    // the password of an account with a second factor: the sign-in waits for the code
    before: async (page) => {
      const account = PEOPLE.twoFactor[variant()];
      await page.goto('/login');
      await login(page, account.email, account.password);
      await page.waitForURL(/\/two-factor-challenge$/);
    },
  },
  { name: 'invitation', page: 'Auth/Invitation', guest: true, invites: true, path: (ids) => ids.invitation },
  // a link of an invitation without its signature: 403
  { name: 'error page', page: 'Errors/Error', guest: true, status: 403, path: () => '/invitations/a11y' },

  // signed in as Erik Ende (org admin)
  { name: 'not found', page: 'Errors/NotFound', status: 404, path: () => '/a11y-nowhere' },
  // the dashboard of Lene: as a rule nothing waits for her (WEBU-249)
  { name: 'dashboard', page: 'Dashboard/Index', path: () => '/', person: 'lene' },
  { name: 'item page', page: 'Items/Show', path: () => '/items/WEB-47' },
  { name: 'history', page: 'Inbox/Index', path: () => '/history' },
  { name: 'projects', page: 'Projects/Index', path: () => '/projects' },
  { name: 'project items', page: 'Projects/Show', path: () => '/projects/WEB' },
  { name: 'project settings', page: 'Projects/Settings', path: () => '/projects/WEB/settings/general' },
  { name: 'organization settings', page: 'Settings/Organization', path: () => '/settings/general' },
  { name: 'personal settings', page: 'Settings/Personal', path: () => '/me/profile' },
  { name: 'templates', page: 'Templates/Index', path: () => '/projects/WEB/templates' },
  { name: 'views', page: 'Views/Index', path: () => '/views' },
  { name: 'view', page: 'Views/Show', path: (ids) => `/views/${ids.view}` },
  { name: 'wiki', page: 'Wiki/Show', path: () => '/projects/WEB/wiki' },

  // the states of the screens
  {
    name: 'narrow window',
    page: 'Projects/Show',
    path: () => '/projects/WEB',
    // below 768 px the notice covers every page (shell/PageStates.tsx)
    state: async (page) => {
      await page.setViewportSize({ width: 600, height: 800 });
      await expect(page.getByRole('heading', { level: 1, name: en('shell.narrow.title') })).toBeVisible();
    },
  },
  {
    name: 'palette',
    page: 'Projects/Show',
    path: () => '/projects/WEB',
    state: async (page) => {
      await pressMod(page, 'k');
      await expect(page.getByRole('dialog', { name: en('palette.title') }).getByRole('option').first()).toBeVisible();
    },
  },
  {
    name: 'shortcut help',
    page: 'Projects/Show',
    path: () => '/projects/WEB',
    state: async (page) => {
      await page.keyboard.press('?');
      await expect(page.getByRole('dialog', { name: en('shortcuts.help.title') })).toBeVisible();
    },
  },
  {
    name: 'item preview',
    page: 'Projects/Show',
    path: () => '/projects/WEB',
    state: async (page) => {
      await onList(page, 'j', ' ');
      await expect(page.getByRole('dialog', { name: en('items.peek.label') }).locator('[data-item-title]')).toBeVisible();
    },
  },
  // the preview of a child names its epic in its head (WEBU-83)
  {
    name: 'item preview of a child',
    page: 'Projects/Show',
    path: () => `/projects/WEB?filter=${encodeURIComponent(JSON.stringify([{ field: 'parent', op: 'is_not_empty' }]))}`,
    state: async (page) => {
      await onList(page, 'j', ' ');
      await expect(page.getByRole('dialog', { name: en('items.peek.label') }).locator('[data-peek-epic]')).toBeVisible();
    },
  },
  {
    name: 'create dialog',
    page: 'Projects/Show',
    path: () => '/projects/WEB',
    state: async (page) => {
      await onList(page, 'c');
      const dialog = page.getByRole('dialog', { name: en('items.create.title') });
      await expect(dialog.getByRole('textbox', { name: new RegExp(`^${en('items.create.title_label')}`) })).toBeFocused();
    },
  },
  {
    name: 'defer dialog',
    page: 'Items/Show',
    path: () => '/items/WEB-47',
    state: async (page) => {
      await expect(page.locator('[data-item-title]')).toBeVisible();
      await expect(page.getByRole('complementary', { name: en('items.detail.fields.label') }).getByRole('combobox', { name: new RegExp(`^${en('items.fields.state.label')}: `) })).toBeVisible();
      await pressMod(page, 'k');
      const palette = page.getByRole('dialog', { name: en('palette.title') });
      await expect(palette.getByRole('combobox', { name: en('palette.input') })).toBeFocused();
      await page.keyboard.type('Defer');
      await expect(palette.getByRole('option', { name: new RegExp(`^${en('items.commands.defer')}`) })).toHaveAttribute('aria-selected', 'true');
      await page.keyboard.press('Enter');
      await expect(page.getByRole('dialog', { name: en('items.defer.title', { key: 'WEB-47' }) })).toBeVisible();
    },
  },
  // questions at an item (WEBU-247): an open one with its form, an answered one in the activity, one the reader may not answer
  {
    name: 'open question',
    page: 'Items/Show',
    path: () => '/items/WEB-47',
    state: async (page) => {
      const key = await a11yQuestion(page, false);
      await page.goto(`/items/${key}`);
      await expect(page.locator('[data-question-card]')).toBeVisible();
      await page.locator('[data-question-card] summary').press('Enter');
    },
    cleanup: (page) => removeA11yQuestion(page),
  },
  // a question that approves a skill proposal (WEBU-311): its projects and the text of the version at the option
  {
    name: 'skill question',
    page: 'Items/Show',
    path: () => '/items/WEB-47',
    state: async (page) => {
      const key = await a11ySkillQuestion(page);
      await page.goto(`/items/${key}`);
      const skills = page.locator('[data-question-skills]');
      await expect(skills).toBeVisible();
      await skills.locator('summary').press('Enter');
      await expect(skills.locator('pre')).toBeVisible();
    },
    cleanup: (page) => removeA11yQuestion(page),
  },
  // the dashboard with a question to Erik and a run of Kira on a runner, another waiting, all at WEB-47 (WEBU-249): no
  // project of its own, the identifiers of the a11y projects are few
  {
    name: 'dashboard with entries',
    page: 'Dashboard/Index',
    path: () => '/',
    state: async (page) => {
      const me = ((await (await api(page, 'GET', '/api/v1/me')).json()) as { data: { id: string } }).data.id;
      const asked = await api(page, 'POST', '/api/v1/work-items/WEB-47/questions', { addressee_id: me, summary: 'Ship the contact form?', options: [{ id: 'yes', label: 'Ship it' }, { id: 'no', label: 'Not yet' }] });
      expect(asked.status(), await asked.text()).toBe(201);
      dashboardQuestion = ((await asked.json()) as { data: { id: string } }).data.id;
      const item = ((await (await api(page, 'GET', '/api/v1/work-items/WEB-47')).json()) as { data: { id: string } }).data.id;
      dashboardRunner = createE2eRunnerRow('a11y dashboard', { runs: [{ itemId: item, status: 'running' }, { itemId: item, status: 'waiting' }] }).id;
      await page.goto('/');
      await expect(page.locator('[data-question-card]').filter({ hasText: 'Ship the contact form?' })).toBeVisible();
      await expect(page.getByRole('region', { name: en('dashboard.agents.title') }).getByRole('link', { name: /^WEB-47 / }).first()).toBeVisible();
    },
    cleanup: async (page) => {
      if (dashboardRunner !== null) await removeE2eRunner(page, dashboardRunner);
      if (dashboardQuestion !== null) expect([200, 409]).toContain((await api(page, 'POST', `/api/v1/questions/${dashboardQuestion}/withdraw`)).status());
      dashboardRunner = null;
      dashboardQuestion = null;
    },
  },
  // the dashboard with the manager (WEBU-261): its round waits for a runner and filed a bug in WEB, a link of its day
  {
    name: 'dashboard with the manager',
    page: 'Dashboard/Index',
    path: () => '/',
    state: async (page) => {
      dashboardManager = await createE2eManager(page);
      const member = await api(page, 'POST', '/api/v1/projects/WEB/members', { user_id: dashboardManager.id, role: 'member' });
      expect(member.status(), await member.text()).toBe(201);
      const round = await dashboardManager.queueRound();
      const filed = await round.post('/api/v1/work-items', { data: { project_id: 'WEB', title: `E2E ${variant()} ${runId()} Checkout fails` } });
      expect(filed.status(), await filed.text()).toBe(201);
      dashboardBug = ((await filed.json()) as { data: { key: string } }).data.key;
      await round.dispose();
      await page.goto('/');
      const agents = page.getByRole('region', { name: en('dashboard.agents.title') });
      await expect(agents.getByText(en('dashboard.agents.manager.round_waiting'))).toBeVisible();
      await expect(agents.getByRole('link', { name: dashboardBug, exact: true })).toBeVisible();
    },
    cleanup: async (page) => {
      if (dashboardBug !== null) expect([200, 204, 404]).toContain((await api(page, 'DELETE', `/api/v1/work-items/${dashboardBug}`)).status());
      if (dashboardManager !== null) {
        await api(page, 'DELETE', `/api/v1/projects/WEB/members/${dashboardManager.id}`);
        await dashboardManager.cleanup();
      }
      dashboardBug = null;
      dashboardManager = null;
    },
  },
  {
    name: 'answered question',
    page: 'Items/Show',
    path: () => '/items/WEB-47',
    state: async (page) => {
      const key = await a11yQuestion(page, true);
      await page.goto(`/items/${key}`);
      await expect(page.locator('[data-question-answer]')).toBeVisible();
    },
    cleanup: (page) => removeA11yQuestion(page),
  },
  {
    name: 'question the reader may not answer',
    page: 'Items/Show',
    person: 'lene',
    path: () => '/items/WEB-47',
    state: async (page) => {
      const users = (await (await api(page, 'GET', '/api/v1/users?per_page=100')).json()) as { data: { id: string; email?: string; handle: string }[] };
      const mara = users.data.find((user) => user.handle === 'mara')!;
      const items = (await (await api(page, 'GET', '/api/v1/work-items?filter[project]=WEB&filter[state_category]=unstarted&per_page=1')).json()) as { data: { key: string }[] };
      const key = items.data[0]!.key;
      const asked = await api(page, 'POST', `/api/v1/work-items/${key}/questions`, { addressee_id: mara.id, summary: 'Is the imprint final?', options: [{ id: 'yes', label: 'Yes' }] });
      expect(asked.status()).toBe(201);
      lenesQuestion = ((await asked.json()) as { data: { id: string } }).data.id;
      await page.goto(`/items/${key}`);
      await expect(page.locator(`[data-question-card="${lenesQuestion}"]`)).toContainText(tr('de', 'questions.card.cannot_answer'));
    },
    cleanup: async (page) => {
      if (lenesQuestion !== null) await api(page, 'POST', `/api/v1/questions/${lenesQuestion}/withdraw`);
      lenesQuestion = null;
    },
  },
  // a deferred item (WEBU-141): its note, the list that leaves it out and says so, and the list that shows it with its mark
  {
    name: 'deferred item',
    page: 'Items/Show',
    path: () => '/items/WEB-47',
    state: async (page) => {
      const { key } = await a11yDeferred(page);
      await page.goto(`/items/${key}`);
      await expect(page.locator('[data-deferred-note]')).toBeVisible();
    },
    cleanup: (page) => removeA11yDeferred(page),
  },
  {
    name: 'list with deferred items left out',
    page: 'Projects/Show',
    path: () => '/projects/WEB',
    state: async (page) => {
      const { identifier } = await a11yDeferred(page);
      await page.goto(`/projects/${identifier}`);
      await expect(page.locator('[data-show-deferred]')).toBeVisible();
    },
    cleanup: (page) => removeA11yDeferred(page),
  },
  {
    name: 'list with deferred items shown',
    page: 'Projects/Show',
    path: () => '/projects/WEB',
    state: async (page) => {
      const { identifier } = await a11yDeferred(page);
      await page.goto(`/projects/${identifier}?deferred=1&layout=list`);
      await expect(page.locator('[data-deferred]').first()).toBeVisible();
    },
    cleanup: (page) => removeA11yDeferred(page),
  },
  {
    name: 'item with agent runs',
    page: 'Items/Show',
    path: () => '/items/WEB-47',
    // a running run with its log, a review with findings, a pull request with red CI and its checks (WEBU-28)
    state: async (page) => {
      const { running } = await a11yAgentItems(page);
      await page.goto(`/items/${running}`);
      await expect(page.getByRole('log', { name: en('items.agents.log.label', { run: en('settings.runners.run.type.work') }) })).toContainText('12 passed');
      await expect(page.getByRole('list', { name: en('items.prs.list', { key: running }) })).toBeVisible();
    },
    cleanup: (page) => removeA11yRunners(page),
  },
  {
    name: 'item with agent notices',
    page: 'Items/Show',
    path: () => '/items/WEB-47',
    // the brake with a failed run started again from its line and a merged pull request; a bot that is no agent here with a
    // run that waits for its offline runner (WEBU-28); the CI of the PR of a strand at work (WEBU-78)
    state: async (page) => {
      const { braked, refused, ci } = await a11yAgentItems(page);
      await page.goto(`/items/${braked}`);
      await expect(page.getByText(en('items.agents.paused.brake_title', { bot: 'Kira', after: en('items.agents.paused.after_corrections.other', { count: 3 }) }))).toBeVisible();
      await page.goto(`/items/${refused}`);
      await expect(page.getByText(en('items.agents.refusal.title', { bot: 'Kira' }))).toBeVisible();
      // last, so axe reads it
      await page.goto(`/items/${ci}`);
      await expect(page.getByText(en('items.agents.ci.pending', { number: 9, done: 1, total: 2 }))).toBeVisible();
    },
    cleanup: (page) => removeA11yRunners(page),
  },
  {
    name: 'item with a run waiting for its retry',
    page: 'Items/Show',
    path: () => '/items/WEB-47',
    // a run that failed with a transient error waits for its retry and may start at once (WEBU-96)
    state: async (page) => {
      const { retry } = await a11yAgentItems(page);
      await page.goto(`/items/${retry}`);
      await expect(page.locator('[data-agent-notice]').getByText(/Waiting for a retry at \d\d:\d\d \(1 of 3\)/)).toBeVisible();
      await expect(page.getByRole('button', { name: en('items.agents.waiting.retry_now') })).toBeVisible();
    },
    cleanup: (page) => removeA11yRunners(page),
  },
  {
    name: 'item its agent put on blocked',
    page: 'Items/Show',
    path: () => '/items/WEB-47',
    // the agent waits for a blocker, or for an answer: what wakes it (spec Agenten 7.2, 10)
    state: async (page) => {
      const { blocker, answer } = await a11yAgentWaits(page);
      await page.goto(`/items/${blocker}`);
      await expect(page.locator('[data-agent-waits]')).toContainText(en('items.agents.waits.blockers_title', { bot: 'Kira', keys: '' }).trim());
      // last, so axe reads it
      await page.goto(`/items/${answer}`);
      await expect(page.getByText(en('items.agents.waits.answer_title', { bot: 'Kira' }))).toBeVisible();
    },
    cleanup: (page) => removeA11yWaits(page),
  },
  {
    name: 'item with agent stopped by GitHub',
    page: 'Items/Show',
    path: () => '/items/WEB-47',
    // a strand GitHub stopped: disconnected (`Resume` waits for the repo of the project), and a guard that names the run
    // of the item (WEBU-28)
    state: async (page) => {
      const { github, guard } = await a11yAgentGitHub(page);
      await page.goto(`/items/${github}`);
      await expect(page.getByText(en('items.agents.paused.github_title', { bot: 'Kira' }))).toBeVisible();
      await page.goto(`/items/${guard}`);
      await expect(page.getByText(en('items.agents.paused.guard_here_title', { bot: 'Kira', branch: 'main' }))).toBeVisible();
    },
    cleanup: async (page) => {
      await disconnectGitHub(page);
      await removeA11yRunners(page);
    },
  },
  {
    name: 'cancel run dialog',
    page: 'Items/Show',
    path: () => '/items/WEB-47',
    state: async (page) => {
      const { running } = await a11yAgentItems(page);
      await page.goto(`/items/${running}`);
      const card = page.getByRole('article', { name: en('items.agents.run.label', { run: en('settings.runners.run.type.work'), bot: 'Kira' }) }).last();
      await press(page, card.getByRole('button', { name: en('settings.runners.runs.cancel') }));
      await expect(page.getByRole('alertdialog', { name: en('items.agents.cancel.title', { run: en('settings.runners.run.type.work') }) })).toBeVisible();
    },
    cleanup: (page) => removeA11yRunners(page),
  },
  {
    name: 'item menu',
    page: 'Items/Show',
    path: () => '/items/WEB-47',
    state: async (page) => {
      await press(page, page.getByRole('button', { name: en('items.detail.more') }));
      await expect(page.getByRole('menu')).toBeVisible();
    },
  },
  {
    name: 'comment reply',
    page: 'Items/Show',
    path: () => '/items/WEB-47',
    // "Reply" at a comment of the demo team: the composer open with the author's mention (WEBU-214); nothing is sent
    state: async (page) => {
      await press(page, page.getByRole('button', { name: en('items.comments.reply') }).first());
      const editor = page.getByRole('textbox', { name: en('editor.label.comment') });
      await expect(editor).toBeFocused();
      await expect(editor.locator('.rt-mention')).toHaveCount(1);
    },
  },
  {
    name: 'image viewer',
    page: 'Items/Show',
    path: () => '/items/WEB-47',
    // a comment with a picture of its own (WEBU-7), on an item of a project of its own: the demo texts hold none, and
    // a comment on a demo item would notify its watchers
    state: async (page) => {
      const project = await createE2eProject(page, e2eName(), { types: ['Task'] });
      const item = await createItem(page, { project_id: project.id, title: e2eName() });
      const picture = await uploadViaApi(page, project.id, { name: 'a11y.png', type: 'image/png', bytes: pngBytes(40, 30) });
      const comment = await api(page, 'POST', `/api/v1/work-items/${item.id}/comments`, {
        body_json: { type: 'doc', content: [{ type: 'image', attrs: { attachmentId: picture.id, alt: e2eName() } }] },
      });
      expect(comment.status()).toBe(201);
      await page.goto(`/items/${item.key}`);
      await press(page, page.getByRole('link', { name: tr('en', 'editor.image.view', { name: e2eName() }) }));
      await expect(page.getByRole('dialog', { name: e2eName() }).getByRole('img', { name: e2eName() })).toBeVisible();
    },
    cleanup: async (page) => {
      const response = await api(page, 'GET', '/api/v1/projects?per_page=100&include_archived=1');
      const { data } = (await response.json()) as { data: { identifier: string; name: string }[] };
      await page.goto('/');
      for (const project of data.filter((entry) => entry.name === e2eName())) await removeE2eProject(page, project.identifier);
    },
  },
  {
    name: 'compare block',
    page: 'Items/Show',
    path: () => '/items/WEB-47',
    // a comment with a before and after block (WEBU-270), written as Markdown like an agent does, in the editor of the
    // description too, opened for editing; a project of its own, as for the image viewer
    state: async (page) => {
      const project = await createE2eProject(page, e2eName(), { types: ['Task'] });
      const item = await createItem(page, { project_id: project.id, title: e2eName() });
      const before = await uploadViaApi(page, project.id, { name: 'vorher.png', type: 'image/png', bytes: pngBytes(40, 30) });
      const after = await uploadViaApi(page, project.id, { name: 'nachher.png', type: 'image/png', bytes: pngBytes(40, 30) });
      const block = `\`\`\`compare\n![Vorher](attachment:${before.id})\n![Nachher](attachment:${after.id})\n\`\`\``;
      expect((await api(page, 'POST', `/api/v1/work-items/${item.id}/comments`, { body: block })).status()).toBe(201);
      expect((await api(page, 'PATCH', `/api/v1/work-items/${item.id}`, { description: block })).status()).toBe(200);
      await page.goto(`/items/${item.key}`);
      await expect(page.getByRole('slider', { name: tr('en', 'editor.compare.slider', { before: 'Vorher', after: 'Nachher' }) })).toHaveCount(2);
      const edit = page.getByRole('button', { name: tr('en', 'editor.compare.edit') });
      await press(page, edit);
      await expect(page.getByRole('textbox', { name: tr('en', 'editor.compare.caption_before') })).toBeVisible();
      await press(page, page.getByRole('button', { name: tr('en', 'editor.compare.mode_toggle') }));
      await expect(page.getByRole('button', { name: 'Vorher', exact: true })).toBeVisible();
    },
    cleanup: async (page) => {
      const response = await api(page, 'GET', '/api/v1/projects?per_page=100&include_archived=1');
      const { data } = (await response.json()) as { data: { identifier: string; name: string }[] };
      await page.goto('/');
      for (const project of data.filter((entry) => entry.name === e2eName())) await removeE2eProject(page, project.identifier);
    },
  },
  {
    name: 'display menu',
    page: 'Projects/Show',
    path: () => '/projects/WEB',
    state: async (page) => {
      await press(page, page.getByRole('button', { name: en('items.display.label') }));
      await expect(page.getByRole('dialog')).toBeVisible();
    },
  },
  {
    name: 'display menu with blocked items hidden',
    page: 'Projects/Show',
    path: () => '/projects/WEB?blocked=0',
    state: async (page) => {
      await press(page, page.getByRole('button', { name: en('items.display.label') }));
      await expect(page.getByRole('switch', { name: en('items.display.hide_blocked'), checked: true })).toBeVisible();
    },
  },
  {
    name: 'board',
    page: 'Projects/Show',
    path: () => '/projects/WEB',
    state: async (page) => {
      await onList(page, '1');
      await expect(page.locator('[data-board-list]').first()).toBeVisible();
    },
  },
  {
    name: 'board with empty columns hidden',
    page: 'Projects/Show',
    path: () => '/projects/WEB?empty=0',
    state: async (page) => {
      await onList(page, '1');
      await expect(page.locator('[data-board-list]').first()).toBeVisible();
    },
  },
  {
    name: 'board with a column hidden by hand',
    page: 'Projects/Show',
    path: () => '/projects/WEB?group=priority&hidden=none',
    state: async (page) => {
      await onList(page, '1');
      await expect(page.locator('[data-show-column]').first()).toBeVisible();
    },
  },
  {
    name: 'table',
    page: 'Projects/Show',
    path: () => '/projects/WEB',
    state: async (page) => {
      await onList(page, '3');
      await expect(page.getByRole('grid')).toBeVisible();
    },
  },
  {
    name: 'timeline',
    page: 'Projects/Show',
    path: () => '/projects/WEB',
    state: async (page) => {
      await onList(page, '4');
      await expect(page.locator('[data-timeline-scroller]')).toBeVisible();
    },
  },
  {
    name: 'filter menu',
    page: 'Projects/Show',
    path: () => '/projects/WEB',
    state: async (page) => {
      await onList(page, 'f');
      await expect(page.getByRole('combobox', { name: en('items.filter.add.search') })).toBeFocused();
    },
  },
  {
    name: 'bulk bar',
    page: 'Projects/Show',
    path: () => '/projects/WEB',
    // only a selection: nothing changes
    state: async (page) => {
      await onList(page, 'j', 'x');
      await expect(page.getByRole('group', { name: en('items.bulk.label') })).toBeVisible();
    },
  },
  {
    name: 'wiki page in the editor',
    page: 'Wiki/Show',
    path: (ids) => `/projects/WEB/wiki/${ids.wikiPage}`,
    // the cursor in the text; nothing is typed, so nothing is saved
    state: async (page) => {
      const editor = page.getByRole('textbox', { name: en('editor.label.page') });
      await editor.focus();
      await expect(editor).toBeFocused();
    },
  },
  {
    name: 'versions dialog',
    page: 'Wiki/Show',
    path: (ids) => `/projects/WEB/wiki/${ids.wikiPage}`,
    state: async (page) => {
      await press(page, page.getByRole('button', { name: en('wiki.versions.open') }));
      await expect(page.getByRole('dialog').getByRole('radio').first()).toBeVisible();
    },
  },
  {
    name: 'template editor with a schedule',
    page: 'Templates/Index',
    path: (ids) => `/projects/WEB/templates/${ids.template}`,
    state: async (page) => {
      await expect(page.getByRole('heading', { name: en('templates.editor.schedule') })).toBeVisible();
    },
  },
  {
    name: 'template editor with a status chosen',
    page: 'Templates/Index',
    path: (ids) => `/projects/WEB/templates/${ids.template}`,
    // the status its items begin in (A809), Todo chosen with its hint below; nothing is saved
    state: async (page) => {
      const state = page.getByRole('combobox', { name: new RegExp(`^${en('items.fields.state.label')}`) });
      // locked while the rights load
      await expect(state).not.toHaveAttribute('aria-disabled', 'true');
      await press(page, state);
      await expect(page.getByRole('combobox', { name: en('items.fields.state.placeholder') })).toBeFocused();
      await page.keyboard.type('Todo');
      // the search has narrowed the list: Enter takes Todo
      await expect(page.getByRole('option', { name: 'Backlog', exact: true })).toHaveCount(0);
      await page.keyboard.press('Enter');
      await expect(state).toContainText('Todo');
      await expect(page.getByText(en('templates.editor.state_hint'))).toBeVisible();
    },
  },
  {
    name: 'template editor with several labels',
    page: 'Templates/Index',
    path: (ids) => `/projects/WEB/templates/${ids.template}`,
    // the chips wrap onto more lines and the field grows with them (WEBU-146); nothing is saved
    state: async (page) => {
      const labels = page.getByRole('combobox', { name: new RegExp(`^${en('items.fields.labels.label')}`) });
      await expect(labels).not.toHaveAttribute('aria-disabled', 'true');
      await press(page, labels);
      await expect(page.getByRole('combobox', { name: en('items.fields.labels.placeholder') })).toBeFocused();
      for (const name of ['Barrierefreiheit', 'Formulare', 'Performance']) {
        await page.keyboard.type(name);
        await expect(page.getByRole('option', { name, exact: true })).toBeVisible();
        await page.keyboard.press('Enter');
        await pressMod(page, 'a');
        await page.keyboard.press('Backspace');
      }
      await page.keyboard.press('Escape');
      await expect(labels).toContainText('Performance');
      expect((await labels.boundingBox())?.height).toBeGreaterThan(44);
    },
  },
  {
    name: 'token dialog with the plain text',
    page: 'Settings/Personal',
    path: () => '/me/api',
    state: async (page) => {
      await press(page, page.getByRole('button', { name: en('settings.api.new_token') }));
      const dialog = page.getByRole('dialog', { name: en('settings.tokens.dialog.new_title') });
      await dialog.getByRole('textbox', { name: en('settings.tokens.dialog.name') }).fill(e2eName());
      await pressMod(page, 'Enter');
      await expect(page.getByRole('dialog', { name: en('settings.tokens.dialog.created_title') }).getByRole('textbox', { name: en('settings.tokens.dialog.token') })).toBeFocused();
    },
    cleanup: async (page) => {
      const response = await api(page, 'GET', '/api/v1/tokens?per_page=100');
      const { data } = (await response.json()) as { data: { id: string; name: string }[] };
      for (const token of data.filter((entry) => entry.name === e2eName())) {
        expect((await api(page, 'DELETE', `/api/v1/tokens/${token.id}`)).status()).toBe(204);
      }
    },
  },
  {
    name: 'webhook dialog',
    page: 'Settings/Organization',
    path: () => '/settings/webhooks',
    state: async (page) => {
      await press(page, page.getByRole('button', { name: en('settings.webhooks.create') }).first());
      await expect(page.getByRole('dialog', { name: en('settings.webhooks.dialog.new_title') }).getByRole('textbox', { name: en('settings.webhooks.dialog.name') })).toBeVisible();
    },
  },
  {
    name: 'webhook secret',
    page: 'Settings/Organization',
    path: () => '/settings/webhooks',
    state: async (page) => {
      await press(page, page.getByRole('button', { name: en('settings.webhooks.create') }).first());
      const dialog = page.getByRole('dialog', { name: en('settings.webhooks.dialog.new_title') });
      await dialog.getByRole('textbox', { name: en('settings.webhooks.dialog.name') }).fill(e2eName());
      await dialog.getByRole('textbox', { name: en('settings.webhooks.dialog.url') }).fill('https://receiver.example.com/hook');
      const group = dialog.getByRole('checkbox', { name: new RegExp(en('settings.webhooks.group.work_item')) }).first();
      await press(page, group, 'Space');
      await expect(group).toBeChecked();
      await pressMod(page, 'Enter');
      await expect(page.getByRole('dialog', { name: en('settings.webhooks.secret.created_title') }).getByRole('textbox', { name: en('settings.webhooks.secret.label') })).toHaveValue(/^whsec_/);
    },
    cleanup: async (page) => {
      const response = await api(page, 'GET', '/api/v1/webhooks?per_page=100');
      const { data } = (await response.json()) as { data: { id: string; name: string }[] };
      for (const webhook of data.filter((entry) => entry.name === e2eName())) await removeE2eWebhook(page, webhook.id);
    },
  },
  {
    name: 'mcp servers with a server of each kind',
    page: 'Settings/Organization',
    path: () => '/settings/mcp-servers',
    state: async (page) => {
      const base = { active: true, url: null, headers: null, command: null, args: null, env: null };
      const slug = `a11y-${variant()}-${runId()}`.toLowerCase();
      await api(page, 'POST', '/api/v1/mcp-servers', { ...base, name: `${e2eName()} http`, slug: `${slug}-http`, kind: 'http', url: 'https://mcp.shop.example.com/mcp', headers: [{ name: 'Authorization', value: 'Bearer a11y-123456' }] });
      await api(page, 'POST', '/api/v1/mcp-servers', { ...base, name: `${e2eName()} local`, slug: `${slug}-local`, kind: 'local', active: false, command: 'npx', args: ['-y', '@example/stats-mcp@1.2.3'], env: [{ name: 'STATS_KEY', value: 'a11y-schluessel' }] });
      await page.reload();
      await expect(page.getByRole('article', { name: `${e2eName()} local` })).toBeVisible();
    },
    cleanup: async (page) => {
      const response = await api(page, 'GET', '/api/v1/mcp-servers?per_page=100');
      const { data } = (await response.json()) as { data: { id: string; name: string }[] };
      for (const server of data.filter((entry) => entry.name.startsWith(e2eName()))) {
        expect((await api(page, 'DELETE', `/api/v1/mcp-servers/${server.id}`)).status()).toBe(204);
      }
    },
  },
  {
    name: 'mcp server dialog',
    page: 'Settings/Organization',
    path: () => '/settings/mcp-servers',
    state: async (page) => {
      await press(page, page.getByRole('button', { name: en('settings.mcp_servers.create') }).first());
      const dialog = page.getByRole('dialog', { name: en('settings.mcp_servers.dialog.new_title') });
      // the local kind shows every field and hint of the form, with a row of a variable
      await press(page, dialog.getByRole('button', { name: en('settings.mcp_servers.kind.local') }), 'Space');
      await press(page, dialog.getByRole('button', { name: en('settings.mcp_servers.dialog.add_env') }));
      await expect(dialog.getByRole('textbox', { name: en('settings.mcp_servers.dialog.value_name', { n: 1 }) })).toBeVisible();
    },
  },
  {
    name: 'project agents with an MCP server',
    page: 'Projects/Settings',
    path: () => '/projects/WEB/settings/agents',
    state: async (page) => {
      const slug = `a11y-${variant()}-${runId()}-project`.toLowerCase();
      const created = await api(page, 'POST', '/api/v1/mcp-servers', { name: `${e2eName()} project`, slug, kind: 'http', active: true, url: 'https://mcp.shop.example.com/mcp', headers: [], command: null, args: null, env: null });
      expect(created.status(), await created.text()).toBe(201);
      await page.reload();
      await expect(page.getByRole('switch', { name: `${e2eName()} project` })).toBeVisible();
    },
    cleanup: async (page) => {
      const response = await api(page, 'GET', '/api/v1/mcp-servers?per_page=100');
      const { data } = (await response.json()) as { data: { id: string; name: string }[] };
      for (const server of data.filter((entry) => entry.name === `${e2eName()} project`)) {
        expect((await api(page, 'DELETE', `/api/v1/mcp-servers/${server.id}`)).status()).toBe(204);
      }
    },
  },
  // the skills (WEBU-169): a skill of each state with an open proposal, a proposed new one, and every dialog
  {
    name: 'skills with a proposal of each kind',
    page: 'Settings/Organization',
    path: () => '/settings/skills',
    state: async (page) => {
      await a11ySkills(page);
      await page.reload();
      await expect(page.getByRole('article', { name: a11ySkill('new') })).toBeVisible();
    },
    cleanup: (page) => removeA11ySkills(page),
  },
  {
    name: 'skill dialog',
    page: 'Settings/Organization',
    path: () => '/settings/skills',
    state: async (page) => {
      await press(page, page.getByRole('button', { name: en('settings.skills.create') }).first());
      const dialog = page.getByRole('dialog', { name: en('settings.skills.dialog.new_title') });
      // sent empty: every field says what it misses
      await pressMod(page, 'Enter');
      await expect(dialog.getByText(en('settings.skills.dialog.name_required'))).toBeVisible();
    },
  },
  {
    name: 'skill versions dialog',
    page: 'Settings/Organization',
    path: () => '/settings/skills',
    state: async (page) => {
      await a11ySkills(page);
      await page.reload();
      await press(page, page.getByRole('button', { name: en('settings.skills.versions_named', { name: a11ySkill('notes') }) }));
      await expect(page.getByRole('dialog', { name: en('settings.skills.versions_dialog.title', { name: a11ySkill('notes') }) }).getByRole('radio').nth(1)).toBeVisible();
    },
    cleanup: (page) => removeA11ySkills(page),
  },
  {
    name: 'skill proposal dialog',
    page: 'Settings/Organization',
    path: () => '/settings/skills',
    state: async (page) => {
      await a11ySkills(page);
      await page.reload();
      await press(page, page.getByRole('button', { name: en('settings.skills.review_named', { name: a11ySkill('notes') }) }));
      const dialog = page.getByRole('dialog', { name: en('settings.skills.proposal.title', { name: a11ySkill('notes') }) });
      await expect(dialog.getByRole('heading', { name: en('settings.skills.proposal.valid', { number: 2 }) })).toBeVisible();
      // asking for the reason of a rejection, sent empty
      await press(page, dialog.getByRole('button', { name: en('settings.skills.proposal.reject') }));
      await press(page, dialog.getByRole('button', { name: en('settings.skills.proposal.reject') }));
      await expect(dialog.getByText(en('settings.skills.proposal.reason_required'))).toBeVisible();
    },
    cleanup: (page) => removeA11ySkills(page),
  },
  {
    name: 'project agents with a skill',
    page: 'Projects/Settings',
    path: () => '/projects/WEB/settings/agents',
    state: async (page) => {
      await a11ySkills(page);
      await page.reload();
      await expect(page.getByRole('switch', { name: a11ySkill('notes') })).toBeVisible();
    },
    cleanup: (page) => removeA11ySkills(page),
  },
  // the variables of the worktree commands (WEBU-178): a stored one, a new row the server refused at its name
  {
    name: 'project agents with variables',
    page: 'Projects/Settings',
    path: () => '/projects/WEB/settings/agents',
    status: 422,
    state: async (page) => {
      await a11yVariables(page);
      await press(page, page.getByRole('button', { name: en('settings.project.agents.variables.add') }));
      await page.keyboard.type('GIT_TOKEN');
      await page.keyboard.press('Tab');
      await page.keyboard.type('a11y-value');
      await pressMod(page, 'Enter');
      await expect(page.getByText(en('field.variable.name_reserved'))).toBeVisible();
      await expect(page.getByRole('textbox', { name: en('settings.project.agents.variables.name', { n: 1 }) })).toHaveValue('STRIPE_TEST_KEY');
    },
    cleanup: (page) => removeA11yVariables(page),
  },
  {
    name: 'runners with a runner',
    page: 'Settings/Organization',
    path: () => '/settings/runners',
    // the screen itself, no dialog: a runner with a report (pots, meters, CLIs, equipment with its warning) and a run,
    // one offline with a waiting run (its banner)
    state: async (page) => {
      const { online, offline, item } = await a11yRunners(page);
      await expect(page.getByRole('article', { name: online.name, exact: true }).getByRole('link', { name: new RegExp(`^${item.key} `) })).toBeVisible();
      await expect(page.getByText(en('settings.runners.waiting.one', { count: 1, name: offline.name }))).toBeVisible();
    },
    cleanup: (page) => removeA11yRunners(page),
  },
  {
    name: 'pairing dialog',
    page: 'Settings/Organization',
    path: () => '/settings/runners',
    state: async (page) => {
      await press(page, page.getByRole('button', { name: en('settings.runners.connect') }).first());
      // a fresh code with its command (making it ends no runner; the code just runs out)
      await expect(page.getByRole('dialog', { name: en('settings.runners.connect') }).getByText(en('settings.runners.pairing.waiting'))).toBeVisible();
    },
  },
  {
    name: 'pairing dialog connected',
    page: 'Settings/Organization',
    path: () => '/settings/runners',
    // the machine redeems the code the dialog shows, as `werkbuch-runner login` does
    state: async (page) => {
      await press(page, page.getByRole('button', { name: en('settings.runners.connect') }).first());
      const command = page.getByRole('dialog', { name: en('settings.runners.connect') }).getByRole('group', { name: en('settings.runners.pairing.command') }).locator('code');
      await expect(command).toHaveText(/--code \S+$/);
      const runner = await redeemRunnerCode(page, (await command.textContent())!.split('--code ')[1]!.trim(), 'a11y paired');
      await expect(page.getByRole('dialog', { name: en('settings.runners.pairing.connected_title', { name: runner.name }) })).toBeVisible({ timeout: 15_000 });
    },
    cleanup: (page) => removeA11yRunners(page),
  },
  {
    name: 'runner places dialog',
    page: 'Settings/Organization',
    path: () => '/settings/runners',
    state: async (page) => {
      const runner = await a11yRunner(page, 'places');
      await press(page, page.getByRole('button', { name: en('settings.runners.action.places_named', { name: runner.name }) }));
      await expect(page.getByRole('dialog', { name: en('settings.runners.slots.title', { name: runner.name }) }).getByRole('textbox', { name: en('settings.runners.pot.total') })).toBeVisible();
    },
    cleanup: (page) => removeA11yRunners(page),
  },
  {
    name: 'runner rename dialog',
    page: 'Settings/Organization',
    path: () => '/settings/runners',
    state: async (page) => {
      const runner = await a11yRunner(page, 'rename');
      await press(page, page.getByRole('button', { name: en('settings.runners.action.rename_named', { name: runner.name }) }));
      await expect(page.getByRole('dialog', { name: en('settings.runners.rename.title', { name: runner.name }) }).getByRole('textbox', { name: en('settings.runners.rename.name') })).toBeVisible();
    },
    cleanup: (page) => removeA11yRunners(page),
  },
  {
    name: 'runner revoke dialog',
    page: 'Settings/Organization',
    path: () => '/settings/runners',
    state: async (page) => {
      const runner = await a11yRunner(page, 'revoke');
      await press(page, page.getByRole('button', { name: en('settings.runners.action.revoke_named', { name: runner.name }) }));
      await expect(page.getByRole('alertdialog', { name: en('settings.runners.revoke.title', { name: runner.name }) })).toBeVisible();
    },
    cleanup: (page) => removeA11yRunners(page),
  },
  {
    name: 'run cancel dialog',
    page: 'Settings/Organization',
    path: () => '/settings/runners',
    state: async (page) => {
      const { online, item } = await a11yRunners(page);
      const task = en('settings.runners.run.type.work');
      await press(page, page.getByRole('article', { name: online.name, exact: true }).getByRole('button', { name: en('settings.runners.runs.cancel_named', { run: task, subject: item.key }) }));
      await expect(page.getByRole('alertdialog', { name: en('settings.runners.cancel.title', { run: task, key: item.key }) })).toBeVisible();
    },
    cleanup: (page) => removeA11yRunners(page),
  },
  {
    name: 'history with cards',
    page: 'Inbox/Index',
    person: 'mara',
    path: () => '/history',
    state: async (page) => {
      await expect(page.getByRole('article').first()).toBeVisible();
    },
  },

  // every section of the settings (the start views are above)
  settings('organization', 'people'),
  settings('organization', 'bots'),
  settings('organization', 'automations'),
  settings('organization', 'workflows'),
  settings('organization', 'types'),
  settings('organization', 'properties'),
  settings('organization', 'labels'),
  settings('organization', 'relation-types'),
  settings('organization', 'resolutions'),
  settings('organization', 'webhooks'),
  settings('organization', 'runners'),
  settings('organization', 'github'),
  settings('organization', 'agents'),
  settings('organization', 'mcp-servers'),
  settings('organization', 'skills'),
  settings('organization', 'system', 'system page'),
  settings('personal', 'security'),
  settings('personal', 'notifications'),
  settings('personal', 'api'),
  settings('project', 'members'),
  settings('project', 'workflow'),
  settings('project', 'types'),
  settings('project', 'agents'),
  {
    name: 'github connected',
    page: 'Settings/Organization',
    path: () => '/settings/github',
    // two apps (A680): one with an installation, a repo of a project with a guard and without a ruleset, a free repo;
    // one of an own account without installation
    state: async (page) => {
      await connectGitHub(page);
      await page.reload();
      const login = a11yGitHub!.login;
      await expect(page.getByRole('list', { name: en('settings.github.repos.label', { login }) }).getByText(en('settings.github.repo.guarded'))).toBeVisible();
      await expect(page.getByRole('region', { name: en('settings.github.app.title', { login: `${login}-me` }) })).toBeVisible();
    },
    cleanup: disconnectGitHub,
  },
  {
    name: 'add GitHub app dialog',
    page: 'Settings/Organization',
    path: () => '/settings/github',
    state: async (page) => {
      await connectGitHub(page);
      await page.reload();
      await press(page, page.getByRole('button', { name: en('settings.github.add.button') }));
      await expect(page.getByRole('dialog', { name: en('settings.github.add.title') })).toBeVisible();
    },
    cleanup: disconnectGitHub,
  },
  {
    name: 'disconnect GitHub dialog',
    page: 'Settings/Organization',
    path: () => '/settings/github',
    state: async (page) => {
      await connectGitHub(page);
      await page.reload();
      const login = a11yGitHub!.login;
      await press(page, page.getByRole('region', { name: en('settings.github.app.title', { login }) }).getByRole('button', { name: `${en('settings.github.disconnect.title')} ${en('settings.github.app.for', { login })}` }));
      await expect(page.getByRole('alertdialog', { name: en('settings.github.disconnect.question', { login }) })).toBeVisible();
    },
    cleanup: disconnectGitHub,
  },
  {
    name: 'project agents with guard',
    page: 'Projects/Settings',
    path: () => '/projects/WEB/settings/agents',
    // the agents of the E2E project whose repo the guard holds: the banner "Unauthorized merge detected"
    state: async (page) => {
      const identifier = await connectGitHub(page);
      await page.goto(`/projects/${identifier}/settings/agents`);
      await expect(page.getByRole('alert', { name: en('settings.project.agents.guard.title', { identifier }) })).toBeVisible();
    },
    cleanup: disconnectGitHub,
  },
  {
    name: 'project agents release tags with error',
    page: 'Projects/Settings',
    path: () => '/projects/WEB/settings/agents',
    // release tickets by tags (the default patterns) whose last update failed: the error with the time of the last good one
    state: async (page) => {
      const identifier = await connectGitHub(page, "'release_mode' => 'tags', 'released_name' => 'v0.4.0', 'release_synced_at' => now()->subHour(), 'release_error' => 'GitHub did not answer.'");
      await page.goto(`/projects/${identifier}/settings/agents`);
      await expect(page.getByText(en('settings.project.agents.release.error'))).toBeVisible();
      await expect(page.getByRole('textbox', { name: new RegExp(`^${en('settings.project.agents.release.tag_patterns')}`) })).toBeVisible();
    },
    cleanup: disconnectGitHub,
  },
  {
    name: 'project agents release branches',
    page: 'Projects/Settings',
    path: () => '/projects/WEB/settings/agents',
    // release tickets by branches: the release branch with the hint on real merges, updated, nothing open
    state: async (page) => {
      const identifier = await connectGitHub(page, "'release_mode' => 'branches', 'release_branch' => 'release', 'release_synced_at' => now()");
      await page.goto(`/projects/${identifier}/settings/agents`);
      await expect(page.getByText(en('settings.project.agents.release.no_open'))).toBeVisible();
      await expect(page.getByRole('textbox', { name: new RegExp(`^${en('settings.project.agents.release.branch')}`) })).toBeVisible();
    },
    cleanup: disconnectGitHub,
  },
  {
    name: 'workflow editor with agent steps',
    page: 'Settings/Organization',
    path: () => '/settings/workflows',
    // the editor of a demo workflow, its section "Agents" with the steps (WEBU-27) and the boxes of the statuses the
    // agents may set, the always allowed ones locked with their reason (WEBU-112)
    state: async (page) => {
      await press(page, page.getByRole('link', { name: new RegExp(`^${en('settings.workflows.edit')} `) }).first());
      await expect(page.getByRole('region', { name: en('settings.workflows.agents.title') })).toBeVisible();
      await expect(page.getByRole('group', { name: en('settings.workflows.agents.allowed.title') })).toBeVisible();
    },
  },
  {
    name: 'bot agent',
    page: 'Settings/Organization',
    path: () => '/settings/bots',
    // Kira of the demo as an agent: Mara is responsible for it, so the form shows (WEBU-27)
    state: async (page) => {
      await press(page, page.getByRole('link', { name: new RegExp(`${en('settings.bots.agent.for', { name: 'Kira' })}$`) }));
      await expect(page.getByRole('switch', { name: en('settings.bot_agent.enabled') })).toBeVisible();
    },
  },
  {
    name: 'bot agent as the manager',
    page: 'Settings/Organization',
    path: () => '/settings/bots',
    // the role Manager chosen, not saved: its hint and the link to the settings of the round (WEBU-253)
    state: async (page) => {
      await press(page, page.getByRole('link', { name: new RegExp(`${en('settings.bots.agent.for', { name: DEMO_AGENT })}$`) }));
      await press(page, page.getByRole('group', { name: en('settings.bot_agent.role.label') }).getByRole('button', { name: en('settings.bot_agent.role.manager') }));
      await expect(page.getByRole('link', { name: en('settings.bot_agent.role.settings_link') })).toBeVisible();
    },
  },
  {
    name: 'bot projects dialog',
    page: 'Settings/Organization',
    path: () => '/settings/bots',
    // the projects of Kira of the demo, kept at the bot: all projects or a selection, and the role (WEBU-273)
    state: async (page) => {
      await press(page, page.getByRole('button', { name: `${en('settings.bots.projects.edit')} ${en('settings.bots.agent.for', { name: DEMO_AGENT })}` }));
      await expect(page.getByRole('dialog', { name: en('settings.bots.projects.title', { name: DEMO_AGENT }) }).getByRole('switch', { name: en('settings.bots.projects.all') })).toBeVisible();
    },
  },
  {
    name: 'agent rules with the contract open',
    page: 'Settings/Organization',
    path: () => '/settings/agents',
    // the working rules of "Review" with its contract unfolded (WEBU-32)
    state: async (page) => {
      await press(page, page.getByRole('tab', { name: en('settings.runners.run.type.review') }));
      await press(page, page.getByText(en('settings.agent_rules.contract.title', { type: en('settings.runners.run.type.review') })));
      await expect(page.locator('pre[lang="en"]')).toBeVisible();
    },
  },
  {
    name: 'type dialog',
    page: 'Settings/Organization',
    path: () => '/settings/types',
    // a new type with the field "Guidance for agents" (WEBU-32)
    state: async (page) => {
      await press(page, page.getByRole('button', { name: en('settings.types.create'), exact: true }).first());
      await expect(page.getByRole('dialog', { name: en('settings.types.create') }).getByRole('textbox', { name: new RegExp(en('settings.types.dialog.guidance_label').replace(/[()]/g, '\\$&')) })).toBeVisible();
    },
  },
  {
    name: 'label dialog with a model',
    page: 'Settings/Organization',
    path: () => '/settings/labels',
    // a new label with a model for agents chosen, the hint of its CLI below (WEBU-32)
    state: async (page) => {
      await press(page, page.getByRole('button', { name: en('settings.labels.create'), exact: true }).first());
      const dialog = page.getByRole('dialog', { name: en('settings.labels.create') });
      await press(page, dialog.getByRole('combobox', { name: new RegExp(`^${en('settings.labels.dialog.model')}`) }));
      await press(page, page.getByRole('option', { name: 'haiku', exact: true }));
      await expect(dialog.getByText(en('settings.agents.model_for_cli', { cli: 'Claude Code' }))).toBeVisible();
    },
  },
  {
    name: 'bot agent of a bot that cannot be an agent',
    page: 'Settings/Organization',
    path: () => '/settings/bots',
    // the default bot ("Automation") cannot be an agent: the view says why instead of the form (WEBU-27)
    state: async (page) => {
      await press(page, page.getByRole('link', { name: new RegExp(`${en('settings.bots.agent.for', { name: DEFAULT_BOT })}$`) }));
      await expect(page.getByText(en('settings.bot_agent.cannot.title', { name: DEFAULT_BOT }))).toBeVisible();
    },
  },
];

/** The name of the default bot of the demo (the state "bot agent of a bot that cannot be an agent"). */
const DEFAULT_BOT = 'Automation';

/** The agent of the demo (the states "bot projects dialog" and "bot agent as the manager"). */
const DEMO_AGENT = 'Kira';

/** What `connectGitHub` made, for `disconnectGitHub`. */
let a11yGitHub: { apps: string[]; identifier: string; login: string } | null = null;

/**
 * Two GitHub apps of this variant (A680: one per account), an organization with a suspended installation (werkbuch asks
 * GitHub nothing), a repo of an E2E project with the guard on and a free one, and an own account without installation.
 * Answers the identifier of the project. `release` adds columns of the release tickets to the link (PHP array entries).
 */
async function connectGitHub(page: Page, release = ''): Promise<string> {
  const project = await createE2eProject(page, e2eName());
  const login = `e2e-${variant()}-${runId()}`;
  const repo = `${login}/a11y`;
  const answer = JSON.parse(
    artisanEval(
      [
        "$erik = App\\Models\\User::query()->where('email', 'e2e@example.com')->firstOrFail();",
        `$org = App\\Models\\GitHubApp::factory()->account('${login}')->create(['created_by' => $erik->id]);`,
        `$own = App\\Models\\GitHubApp::factory()->account('${login}-me', 'User')->create(['created_by' => $erik->id]);`,
        // without `actions: write`: the row says what the owner has not accepted yet (WEBU-256)
        `$installation = App\\Models\\GitHubInstallation::factory()->create(['github_app_id' => $org->id, 'account_login' => '${login}', 'suspended_at' => now(), 'permissions' => ['contents' => 'write', 'actions' => 'read', 'metadata' => 'read']]);`,
        `$site = App\\Models\\GitHubRepository::factory()->create(['installation_id' => $installation->id, 'full_name' => '${repo}-site']);`,
        `App\\Models\\GitHubRepository::factory()->create(['installation_id' => $installation->id, 'full_name' => '${repo}-docs', 'private' => false]);`,
        `App\\Models\\ProjectRepository::query()->create(['project_id' => '${project.id}', 'repository_id' => $site->id, 'base_branch' => 'main', 'protected' => false, 'guard_detected_at' => now(), 'guard_sha' => 'a41c9e7d00ff11', 'guard_branch' => 'main', ${release}]);`,
        "echo json_encode(['apps' => [$org->id, $own->id]]), PHP_EOL;",
      ].join('\n'),
    ),
  ) as { apps: string[] };
  a11yGitHub = { ...answer, identifier: project.identifier, login };
  return project.identifier;
}

/** The apps of `connectGitHub` with their installations, repos and links, and its project. */
async function disconnectGitHub(page: Page): Promise<void> {
  const made = a11yGitHub;
  a11yGitHub = null;
  if (!made) return;
  await removeE2eProject(page, made.identifier);
  artisanEval([`App\\Models\\GitHubApp::query()->whereIn('id', ${JSON.stringify(made.apps).replace(/"/g, "'")})->delete();`, "echo 'ok', PHP_EOL;"].join('\n'));
}
