import { mkdirSync } from 'node:fs';
import path from 'node:path';
import type { Page } from '@playwright/test';
import { expect, test } from '../fixtures';
import { allEntries, api, artisanEval, pressMod, tr, type DocsLocale } from '../helpers';

/*
 * Screenshots of the docs, committed under docs/public/screenshots/{en,de}/<name>.png: the demo data of each language
 * (DemoSeeder, DemoSeederEn; tests/docs-seed.setup.ts seeds them before the shots and the e2e data after), signed in as
 * Mara, 1440 × 900, light; a shot with `dark` also as <name>-dark.png. Run: pnpm --dir e2e docs:screenshots (it sets the
 * development database back afterwards and compresses the images, e2e/optimize-screenshots.sh); then look at every
 * image before committing it.
 *
 * The demo lives in October 2026: the browser's clock stands still at 2026-10-28 09:30 in Berlin (the "today" of the
 * seed), so "overdue", "today" and "3 hours ago" read the same on every run. The server keeps its own clock: what it
 * computes from now (the next runs of a schedule, the title of the next run) is answered for that day in the spec.
 *
 * Only helpers without `variant()` and `PEOPLE` (VARIANT_CODE, PEOPLE.inbox[variant()], createE2eProject …): they know
 * the two e2e projects, not docs-screenshots-<language>. A type check cannot tell; keep to `api`, `allEntries`, `tr`,
 * `pressMod`.
 */

const OUT = path.resolve(import.meta.dirname, '../../docs/public/screenshots');
const NOW = '2026-10-28T09:30:00+01:00';

/** The server the API reference names in its shot: an address of the example domain, never the host of the dev setup. */
const DOCS_API_SERVER = 'https://werkbuch.example.com/api/v1';

/** The host of DDEV (a real public domain, every name on 127.0.0.1): no shot shows it. */
const DEV_HOST = 'ddev.site';

/** Names of the demo data the shots open, in each language (database/seeders/Demo/Texts). */
const DEMO = {
  de: {
    item: 'Kontaktformular sendet doppelt',
    template: 'Wöchentliche Wartung',
    webhook: 'Deploy-Bot',
    table: 'Studio Nordlicht',
    timeline: 'Roadmap',
    page: 'Seitenstruktur',
    workflow: 'Agentur-Freigabe',
    mcpHttp: 'Shop-Verwaltung',
    mcpLocal: 'Analytics',
    skillNotes: { description: 'Wenn du die Release-Notizen eines Projekts schreibst.', body: '# Release-Notizen\n\n1. Neueste Version oben.\n2. Je Punkt ein Satz, was sich für Kundinnen ändert.', proposed: '# Release-Notizen\n\n1. Neueste Version oben, mit Datum.\n2. Je Punkt ein Satz, was sich für Kundinnen ändert.\n3. Den Key des Items in Klammern.', reason: 'Ich habe die Notizen für WEB zweimal von Hand mit Datum und Key gebaut.' },
    skillCheck: 'Bevor du eine Migration anlegst, die Daten ändert.',
    dashboard: { ask: 'Release 0.4 heute Abend ausrollen?', yes: 'Freigeben', later: 'Später', domain: 'Unter welcher Domain läuft die Staging-Umgebung?', reason: 'Die CI ist zweimal rot geblieben. Bitte schau dir den Test `checkout` an.', bug: 'Checkout zeigt einen leeren Warenkorb' },
    skillNew: { description: 'Bevor du einen Pull Request öffnest.', body: '# Checkliste\n\n- Tests grün\n- Diff gelesen', reason: 'Zweimal kam ein Pull Request mit Debug-Resten.' },
  },
  en: {
    item: 'Contact form sends twice',
    template: 'Weekly maintenance',
    webhook: 'Deploy bot',
    table: 'Studio Northlight',
    timeline: 'Roadmap',
    page: 'Page structure',
    workflow: 'Agency approval',
    mcpHttp: 'Shop admin',
    mcpLocal: 'Analytics',
    skillNotes: { description: 'When you write the release notes of a project.', body: '# Release notes\n\n1. Newest version first.\n2. One sentence per point on what changes for customers.', proposed: '# Release notes\n\n1. Newest version first, with the date.\n2. One sentence per point on what changes for customers.\n3. The key of the item in brackets.', reason: 'I built the notes for WEB twice by hand with date and key.' },
    skillCheck: 'Before you add a migration that changes data.',
    dashboard: { ask: 'Roll out release 0.4 tonight?', yes: 'Approve', later: 'Later', domain: 'Which domain does the staging environment run on?', reason: 'The CI stayed red twice. Please look at the test `checkout`.', bug: 'Checkout shows an empty cart' },
    skillNew: { description: 'Before you open a pull request.', body: '# Checklist\n\n- Tests green\n- Diff read', reason: 'Twice a pull request came with debug leftovers.' },
  },
} satisfies Record<DocsLocale, Record<string, string | Record<string, string>>>;

type Shot = {
  name: string;
  dark?: boolean;
  /** Only in these languages (the API reference has no German). */
  only?: DocsLocale;
  /** Opens the page and waits until it shows what the shot is about. */
  open(page: Page, locale: DocsLocale): Promise<void>;
};

/**
 * What the dashboard shows (WEBU-249), which the demo has not: two questions to Mara (one of Theo with buttons, one of
 * Kira with an input, whose strand waits for the answer), an item Kira gave back to her with its reason, two runs of Kira on a runner since a while
 * before NOW (in UTC: the columns keep no offset), two waiting runs and a strand whose pull request waits for the CI (WEB gets the steps of the agents for
 * it). Klaus is the manager (WEBU-261): his last round ended a moment before NOW, and today it nudged WEB-42, filed a
 * bug in WEB and handed WEB-47 to Theo (with the token of the round, as a round does). Once per language: the second
 * theme finds the first question and adds nothing.
 */
function demoDashboard(locale: DocsLocale): void {
  const json = JSON.stringify({ now: NOW, ...DEMO[locale].dashboard }).replace(/\\/g, '\\\\').replace(/'/g, "\\'");
  const done = artisanEval(
    [
      `$p = json_decode('${json}', true);`,
      "if (! App\\Models\\Question::query()->where('summary', $p['ask'])->exists()) {",
      "$at = Carbon\\CarbonImmutable::parse($p['now'])->utc();",
      "$u = fn ($handle) => App\\Models\\User::query()->where('handle', $handle)->sole();",
      "$item = fn ($key) => App\\Models\\WorkItem::query()->whereHas('project', fn ($q) => $q->where('identifier', explode('-', $key)[0]))->where('number', (int) explode('-', $key)[1])->sole();",
      "$mara = $u('mara'); $kira = $u('kira');",
      "App\\Models\\Question::factory()->create(['work_item_id' => $item('WEB-47')->id, 'asked_by' => $u('theo')->id, 'addressee_id' => $mara->id, 'summary' => $p['ask'], 'options' => [['id' => 'yes', 'label' => $p['yes']], ['id' => 'later', 'label' => $p['later']]], 'created_at' => $at->subHours(2)]);",
      "App\\Models\\Question::factory()->create(['work_item_id' => $item('WEB-45')->id, 'asked_by' => $kira->id, 'addressee_id' => $mara->id, 'summary' => $p['domain'], 'options' => null, 'input' => ['kind' => 'text', 'label' => 'Domain'], 'created_at' => $at->subHour()]);",
      "$back = $item('WEB-56'); $back->forceFill(['assignee_id' => $mara->id])->save();",
      "App\\Models\\AgentThread::factory()->create(['bot_id' => $kira->id, 'work_item_id' => $back->id, 'status' => 'paused', 'pause_reason' => App\\Actions\\Agents\\PauseThread::REASON, 'pause_kind' => 'person', 'paused_at' => $at->subMinutes(40)]);",
      "App\\Support\\AgentFlow::comment($kira, $back, $p['reason']);",
      "$runner = App\\Models\\Runner::factory()->create(['name' => 'mac-studio']);",
      "$run = fn ($key, $minutes, $step, $pr = null) => App\\Models\\AgentRun::factory()->step($step)->create(['bot_id' => $kira->id, 'work_item_id' => $item($key)->id, 'project_id' => $item($key)->project_id, 'status' => 'running', 'runner_id' => $runner->id, 'started_at' => $at->subMinutes($minutes), 'lease_expires_at' => now()->addHour()]);",
      "$run('WEB-42', 12, 'task');",
      "$run('OPS-12', 3, 'correction')->forceFill(['causes' => [['kind' => 'pull_request', 'reason' => 'ci', 'pr_number' => 31, 'head_sha' => null]]])->save();",
      "App\\Models\\AgentRun::factory()->count(2)->create(['bot_id' => $kira->id, 'work_item_id' => $item('APP-15')->id, 'project_id' => $item('APP-15')->project_id]);",
      "$wf = $item('WEB-52')->project->workflow; $started = $wf->states->filter(fn ($s) => $s->category === App\\Domain\\Workflow\\StateCategory::Started)->sortBy('position')->values();",
      "$wf->forceFill(['agent_states' => ['working' => $started->first()->id, 'review' => $started->last()->id, 'merged' => $wf->states->firstWhere('category', App\\Domain\\Workflow\\StateCategory::Completed)->id]])->save();",
      "$ci = $item('WEB-52'); $ci->forceFill(['assignee_id' => $kira->id, 'state_id' => $started->last()->id])->save();",
      "App\\Models\\AgentThread::factory()->create(['bot_id' => $kira->id, 'work_item_id' => $ci->id, 'pr_number' => 54, 'head_sha' => str_repeat('a', 40)]);",
      "App\\Models\\AgentThread::factory()->create(['bot_id' => $kira->id, 'work_item_id' => $item('WEB-45')->id, 'status' => 'paused', 'pause_reason' => App\\Actions\\Agents\\AwaitAnswer::REASON]);",
      "$klaus = App\\Models\\User::factory()->bot($mara)->create(['name' => 'Klaus', 'handle' => 'klaus']);",
      "App\\Models\\AgentConfig::factory()->create(['bot_id' => $klaus->id, 'role' => 'manager', 'enabled' => false]);",
      "app(App\\Access\\RoleAssignments::class)->setProjectRole($klaus, $item('WEB-42')->project, App\\Access\\ProjectRole::Member);",
      "$round = App\\Models\\AgentRun::factory()->create(['type' => 'manage', 'bot_id' => $klaus->id, 'project_id' => null, 'work_item_id' => null, 'status' => 'succeeded', 'started_at' => $at->subMinutes(6), 'finished_at' => $at->subMinutes(2)]);",
      "$round->forceFill(['created_at' => $at->subMinutes(6)])->save(); App\\Support\\RunTokens::issue($round);",
      "$by = new App\\Support\\Actor($klaus, App\\Support\\Actor::VIA_API, token: App\\Models\\PersonalAccessToken::query()->where('agent_run_id', $round->id)->sole());",
      "$again = App\\Models\\AgentRun::factory()->create(['bot_id' => $kira->id, 'work_item_id' => $item('WEB-42')->id, 'project_id' => $item('WEB-42')->project_id, 'status' => 'succeeded', 'finished_at' => $at->subMinutes(3)]);",
      "Illuminate\\Support\\Facades\\DB::transaction(fn () => App\\Events\\EventRecorder::record(App\\Events\\EventType::AgentRunQueued, $by, $again, $again->project, [], ['item_id' => $again->work_item_id]));",
      "App\\Actions\\WorkItems\\CreateWorkItem::run($by, ['project_id' => $item('WEB-42')->project_id, 'title' => $p['bug']]);",
      "App\\Actions\\WorkItems\\UpdateWorkItem::run($by, $item('WEB-47'), ['assignee_id' => $u('theo')->id]);",
      '}',
      "echo 'ok', PHP_EOL;",
    ].join('\n'),
  );
  expect(done).toBe('ok');
}

/** The id of the entry of a list of the API whose `name` is `name`. */
async function idOf(page: Page, list: string, name: string): Promise<string> {
  const entry = (await allEntries(page, list)).find((row) => row.name === name);
  expect(entry, `${list} has no "${name}"`).toBeTruthy();
  return String(entry!.id);
}

type PageNode = { id: string; title: string; children: PageNode[] };

/** The id of the wiki page of WEB whose title is `title` (the tree of the API, every level). */
async function pageOf(page: Page, title: string): Promise<string> {
  const response = await api(page, 'GET', '/api/v1/projects/WEB/pages');
  expect(response.status(), await response.text()).toBe(200);
  const find = (nodes: PageNode[]): PageNode | undefined => nodes.map((node) => (node.title === title ? node : find(node.children))).find(Boolean);
  const found = find(((await response.json()) as { data: PageNode[] }).data);
  expect(found, `WEB has no page "${title}"`).toBeTruthy();
  return found!.id;
}

/**
 * The API reference reads the server of the instance from /api/openapi.json, here the host of DDEV: the shot shows an
 * address of the example domain instead (the document of the server, only `servers` replaced).
 */
async function answerOpenApiWithTheExampleServer(page: Page): Promise<void> {
  await page.route('**/api/openapi.json', async (route) => {
    const response = await route.fetch();
    const document = (await response.json()) as { servers?: { url: string }[] };
    expect(document.servers?.length, 'the OpenAPI document names its server').toBeGreaterThan(0);
    return route.fulfill({ response, json: { ...document, servers: [{ url: DOCS_API_SERVER }] } });
  });
}

/**
 * The next runs of a schedule and the title of the next run come from the server's clock, which a spec cannot stop: on
 * the page of the weekly maintenance (Mondays 09:00 in Berlin) the preview answers what the server would have answered
 * at the browser's 2026-10-28 09:30. Any other schedule goes to the server.
 */
async function answerPreviewOnTheDayOfTheSeed(page: Page, locale: DocsLocale): Promise<void> {
  const monday = new Date('2026-11-02T08:00:00Z');
  const runs = [0, 7, 14, 21, 28].map((days) => new Date(monday.getTime() + days * 86_400_000).toISOString().replace('.000Z', '.000000Z'));
  // the month names the server fills in come from the language of the organisation, the demo's (A353)
  const filled: Record<string, string> = { date: '2026-11-02', week: '45', month: '11', month_name: tr(locale, 'schedule.month.november'), quarter: '4', year: '2026' };
  await page.route('**/api/v1/templates/preview', async (route) => {
    const body = route.request().postDataJSON() as { schedule?: { frequency?: string; weekdays?: number[]; time?: string; paused?: boolean }; title?: string };
    const schedule = body.schedule ?? {};
    if (schedule.frequency !== 'weekly' || schedule.time !== '09:00' || JSON.stringify(schedule.weekdays) !== '[1]' || schedule.paused) {
      return route.continue();
    }
    const title = typeof body.title === 'string' ? body.title.replace(/\{([a-z_]+)\}/g, (match, name: string) => filled[name] ?? match) : null;
    return route.fulfill({ json: { data: { runs, title } } });
  });
}

/**
 * The skills of the shots (WEBU-169); the demo has none, so the shots add them: `release-notes` in version 2 with an
 * open proposal, `migration-check` switched off, and a proposed new `pr-checklist`. An agent proposes only in a run, so
 * the shot proposes as the org admin and the answers name the demo bot and WEB-47 as where the proposals came from.
 */
async function demoSkills(page: Page, locale: DocsLocale): Promise<string> {
  const texts = DEMO[locale];
  const skills = (await allEntries(page, 'skills')) as { id: string; name: string }[];
  let notes = skills.find((entry) => entry.name === 'release-notes')?.id;
  if (!notes) {
    const created = await api(page, 'POST', '/api/v1/skills', { name: 'release-notes', description: texts.skillNotes.description, body: '# Release notes' });
    expect(created.status(), await created.text()).toBe(201);
    notes = ((await created.json()) as { data: { id: string } }).data.id;
    expect((await api(page, 'PATCH', `/api/v1/skills/${notes}`, { body: texts.skillNotes.body })).status()).toBe(200);
    const check = await api(page, 'POST', '/api/v1/skills', { name: 'migration-check', description: texts.skillCheck, body: '# Migration', active: false });
    expect(check.status(), await check.text()).toBe(201);
    const change = await api(page, 'POST', '/api/v1/skill-proposals', { skill_id: notes, description: texts.skillNotes.description, body: texts.skillNotes.proposed, reason: texts.skillNotes.reason });
    expect(change.status(), await change.text()).toBe(201);
    const fresh = await api(page, 'POST', '/api/v1/skill-proposals', { name: 'pr-checklist', ...texts.skillNew });
    expect(fresh.status(), await fresh.text()).toBe(201);
  }
  const bot = ((await allEntries(page, 'users')) as { id: string; type: string; is_default_bot: boolean }[]).find((entry) => entry.type === 'bot' && !entry.is_default_bot);
  expect(bot, 'the demo has a bot').toBeTruthy();
  const item = ((await (await api(page, 'GET', '/api/v1/work-items/WEB-47')).json()) as { data: { id: string } }).data.id;
  const fromTheBot = (entry: Record<string, unknown>) => ({ ...entry, proposed_by: bot!.id, work_item_id: item, created_at: '2026-10-27T14:20:00.000000Z' });
  await page.route((url) => url.pathname.startsWith('/api/v1/skill-proposals'), async (route) => {
    const response = await route.fetch();
    const body = (await response.json()) as { data: Record<string, unknown> | Record<string, unknown>[] };
    return route.fulfill({ response, json: { ...body, data: Array.isArray(body.data) ? body.data.map(fromTheBot) : fromTheBot(body.data) } });
  });
  return notes;
}

const SHOTS: Shot[] = [
  {
    // the board of WEB by status, also dark (the hero of the landing page follows the theme)
    name: 'board',
    dark: true,
    open: async (page) => {
      await page.goto('/projects/WEB?layout=board');
      await expect(page.locator('[data-card-id]').filter({ hasText: 'WEB-47' })).toBeVisible();
    },
  },
  {
    // WEB-47 with its description, relations and activity
    name: 'item',
    dark: true,
    open: async (page, locale) => {
      await page.goto('/items/WEB-47');
      await expect(page.locator('[data-item-title]')).toContainText(DEMO[locale].item);
      // the reference to WEB-42 in the description is read, the history and the comments are in
      await expect(page.locator('[data-item-detail]').getByText('WEB-42', { exact: true }).first()).toBeVisible();
      await expect(page.getByRole('list', { name: tr(locale, 'items.activity.list') }).getByRole('listitem').first()).toBeVisible();
    },
  },
  {
    // the palette with the search "WEB"
    name: 'palette',
    open: async (page, locale) => {
      await page.goto('/projects/WEB?layout=list');
      await expect(page.locator('[data-nav-target]').first()).toBeVisible();
      // the rail instead of the sidebar: its grain would carry the image over 400 KB, and the palette is the subject
      await page.getByRole('button', { name: tr(locale, 'shell.sidebar.collapse') }).click();
      await expect(page.getByRole('button', { name: tr(locale, 'shell.sidebar.expand') })).toBeVisible();
      await pressMod(page, 'k');
      const input = page.getByRole('combobox', { name: tr(locale, 'palette.input') });
      await expect(input).toBeFocused();
      await page.keyboard.type('WEB');
      const dialog = page.getByRole('dialog');
      await expect(dialog.getByRole('option', { name: /WEB-\d+/ }).first()).toBeVisible();
      // the index swaps its parts one after another: the pages may come later than the items
      await expect(dialog.getByRole('group', { name: tr(locale, 'palette.section.pages') }).getByRole('option').first()).toBeVisible();
      await expect(dialog.getByText(tr(locale, 'palette.searching'))).toHaveCount(0);
    },
  },
  {
    // the editor of the weekly maintenance with its schedule, the template active
    name: 'templates',
    open: async (page, locale) => {
      await answerPreviewOnTheDayOfTheSeed(page, locale);
      await page.goto('/projects/WEB/templates');
      const id = await idOf(page, 'projects/WEB/templates', DEMO[locale].template);
      await page.goto(`/projects/WEB/templates/${id}`);
      await expect(page.getByRole('heading', { level: 1, name: DEMO[locale].template })).toBeVisible();
      const runs = page.getByRole('list', { name: tr(locale, 'schedule.next.title') });
      await expect(runs.getByRole('listitem')).toHaveCount(5);
      await expect(page.getByRole('region', { name: tr(locale, 'templates.editor.preview.label') })).toContainText('45');
    },
  },
  {
    // the log of the deploy bot, the webhook active
    name: 'webhooks',
    open: async (page, locale) => {
      await page.goto('/settings/webhooks');
      const id = await idOf(page, 'webhooks', DEMO[locale].webhook);
      await page.goto(`/settings/webhooks?deliveries=${id}`);
      await expect(page.getByRole('heading', { name: tr(locale, 'settings.webhooks.deliveries_of', { name: DEMO[locale].webhook }) })).toBeVisible();
      await expect(page.getByText(tr(locale, 'settings.webhooks.log.resend'), { exact: true }).first()).toBeVisible();
    },
  },
  {
    // the list of a project, grouped by status
    name: 'list',
    open: async (page) => {
      await page.goto('/projects/WEB?layout=list');
      await expect(page.locator('[data-nav-target]').filter({ hasText: 'WEB-42' })).toBeVisible();
    },
  },
  {
    // the view of the client as a table with its properties
    name: 'table',
    open: async (page, locale) => {
      await page.goto('/views');
      // a view has no layout of its own (WEBU-68): the link names it
      await page.goto(`/views/${await idOf(page, 'views', DEMO[locale].table)}?layout=table`);
      const grid = page.getByRole('grid');
      await expect(grid.getByRole('gridcell').filter({ hasText: 'WEB-47' })).toBeVisible();
    },
  },
  {
    // the roadmap: the epics on the timeline, today on the 28th
    name: 'timeline',
    open: async (page, locale) => {
      await page.goto('/views');
      await page.goto(`/views/${await idOf(page, 'views', DEMO[locale].timeline)}?layout=timeline`);
      await expect(page.locator('[data-timeline-scroller]').getByText('WEB-30').first()).toBeVisible();
      await expect(page.locator('[data-layout-skeleton]')).toHaveCount(0);
    },
  },
  {
    // the inbox of Mara, three unread
    name: 'inbox',
    open: async (page, locale) => {
      await page.goto('/history');
      await expect(page.getByRole('article', { name: /WEB-42/ })).toBeVisible();
      await expect(page.getByRole('heading', { level: 1, name: tr(locale, 'inbox.title') })).toBeVisible();
    },
  },
  {
    // the page structure in the wiki of WEB, with its tree
    name: 'wiki',
    open: async (page, locale) => {
      await page.goto('/projects/WEB/wiki');
      await page.goto(`/projects/WEB/wiki/${await pageOf(page, DEMO[locale].page)}`);
      await expect(page.getByRole('textbox', { name: tr(locale, 'wiki.page.title_label') })).toHaveValue(DEMO[locale].page);
      await expect(page.getByRole('treeitem', { name: new RegExp(DEMO[locale].page) })).toBeVisible();
      // the reference to WEB-48 in the text is read
      await expect(page.locator('.rt-editor').getByText('WEB-48', { exact: true })).toBeVisible();
    },
  },
  {
    // the views of the team
    name: 'views',
    open: async (page, locale) => {
      await page.goto('/views');
      await expect(page.getByRole('link', { name: DEMO[locale].table, exact: true })).toBeVisible();
    },
  },
  {
    // the editor of the agency workflow with its matrix of transitions
    name: 'settings-workflow',
    open: async (page, locale) => {
      await page.goto('/settings/workflows');
      await page.goto(`/settings/workflows?workflow=${await idOf(page, 'workflows', DEMO[locale].workflow)}`);
      const matrix = page.getByRole('grid', { name: tr(locale, 'settings.workflows.matrix.label') });
      await expect(matrix).toBeVisible();
      // the matrix is the subject: it stands below the states, so the page scrolls to it
      await matrix.evaluate((grid) => grid.scrollIntoView({ block: 'center' }));
      await expect(matrix).toBeInViewport({ ratio: 1 });
    },
  },
  {
    // the automations of the organisation, the demo's switched on
    name: 'automations',
    open: async (page, locale) => {
      await page.goto('/settings/automations');
      await expect(page.getByRole('switch', { name: tr(locale, 'automations.auto_archive.title') })).toBeChecked();
    },
  },
  {
    // the MCP servers of the organisation, one of each kind; the demo has none, so the shot adds them (made up, the
    // database is seeded anew for every language)
    name: 'mcp-servers',
    open: async (page, locale) => {
      const servers = [
        { name: DEMO[locale].mcpHttp, slug: 'shop', kind: 'http', url: 'https://mcp.shop.example.com/mcp', headers: [{ name: 'Authorization', value: 'Bearer demo-read-only-1234' }], command: null, args: null, env: null },
        { name: DEMO[locale].mcpLocal, slug: 'analytics', kind: 'local', url: null, headers: null, command: 'npx', args: ['-y', '@example/analytics-mcp@1.4.2'], env: [{ name: 'ANALYTICS_API_KEY', value: 'demo-read-only-5678' }] },
      ];
      const existing = (await allEntries(page, 'mcp-servers')).map((entry) => entry.slug);
      for (const server of servers.filter((server) => !existing.includes(server.slug))) {
        const response = await api(page, 'POST', '/api/v1/mcp-servers', { ...server, active: true });
        expect(response.status(), await response.text()).toBe(201);
      }
      // the servers were made just now, the shot shows them made on the day of the demo
      await page.route((url) => url.pathname === '/api/v1/mcp-servers', async (route) => {
        const response = await route.fetch();
        const body = (await response.json()) as { data: { created_at: string }[] };
        return route.fulfill({ response, json: { ...body, data: body.data.map((entry) => ({ ...entry, created_at: '2026-10-27T14:20:00.000000Z' })) } });
      });
      await page.goto('/settings/mcp-servers');
      await expect(page.getByText(DEMO[locale].mcpLocal, { exact: true })).toBeVisible();
    },
  },
  {
    // the skills of the organisation: a proposed new one, one with an open proposal, one switched off (WEBU-169)
    name: 'skills',
    open: async (page, locale) => {
      await demoSkills(page, locale);
      await page.goto('/settings/skills');
      await expect(page.getByRole('article', { name: 'migration-check' })).toBeVisible();
    },
  },
  {
    // the open proposal for release-notes next to its valid version
    name: 'skill-proposal',
    open: async (page, locale) => {
      await demoSkills(page, locale);
      await page.goto('/settings/skills');
      // the rail instead of the sidebar: its grain and the dialog's would carry the image over 400 KB
      await page.getByRole('button', { name: tr(locale, 'shell.sidebar.collapse') }).click();
      await expect(page.getByRole('button', { name: tr(locale, 'shell.sidebar.expand') })).toBeVisible();
      await page.getByRole('button', { name: tr(locale, 'settings.skills.review_named', { name: 'release-notes' }) }).click();
      const dialog = page.getByRole('dialog', { name: tr(locale, 'settings.skills.proposal.title', { name: 'release-notes' }) });
      await expect(dialog.getByRole('link', { name: /^WEB-47 / })).toBeVisible();
      await expect(dialog.getByRole('heading', { name: tr(locale, 'settings.skills.proposal.valid', { number: 2 }) })).toBeVisible();
    },
  },
  {
    // the skills of WEB: release-notes switched on, migration-check is off in the organisation and not listed
    name: 'project-skills',
    open: async (page, locale) => {
      const notes = await demoSkills(page, locale);
      const on = await api(page, 'PUT', '/api/v1/projects/WEB/skills', { skill_ids: [notes] });
      expect(on.status(), await on.text()).toBe(200);
      await page.goto('/projects/WEB/settings/agents');
      const card = page.getByRole('region', { name: tr(locale, 'settings.project.agents.skills.title') });
      await expect(card.getByRole('switch', { name: 'release-notes' })).toBeChecked();
      await card.evaluate((element) => element.scrollIntoView({ block: 'center' }));
    },
  },
  {
    // the worktree of a project with its setup command and two variables (WEBU-178); the demo has none, so the shot
    // sets them (made-up test keys), then shows the card with the commands
    name: 'project-variables',
    open: async (page, locale) => {
      const current = (await (await api(page, 'GET', '/api/v1/projects/WEB/agents')).json()) as { data: Record<string, unknown> };
      const keys = ['review_bot_id', 'instructions', 'models', 'efforts', 'max_corrections', 'max_conflicts', 'fresh_correction_session', 'review_person_prs', 'comment_on_pr', 'merge_method', 'stop_command', 'teardown_command'];
      const settings = await api(page, 'PUT', '/api/v1/projects/WEB/agents', { ...Object.fromEntries(keys.map((key) => [key, current.data[key]])), setup_command: './scripts/worktree-setup.sh' });
      expect(settings.status(), await settings.text()).toBe(200);
      const variables = await api(page, 'PUT', '/api/v1/projects/WEB/variables', {
        variables: [
          { name: 'STRIPE_SECRET_KEY', value: 'sk_test_demo_1234567890' },
          { name: 'STRIPE_WEBHOOK_SECRET', value: 'whsec_demo_1234567890' },
        ],
      });
      expect(variables.status(), await variables.text()).toBe(200);
      await page.goto('/projects/WEB/settings/agents');
      const title = page.getByRole('heading', { name: tr(locale, 'settings.project.agents.worktree.title'), exact: true });
      await expect(page.getByRole('textbox', { name: tr(locale, 'settings.project.agents.variables.name', { n: 2 }) })).toHaveValue('STRIPE_WEBHOOK_SECRET');
      await title.evaluate((element) => element.scrollIntoView({ block: 'start' }));
    },
  },
  {
    // the dashboard of Mara (WEBU-249): two questions and an item given back, Kira at work, Klaus between rounds (`demoDashboard`)
    name: 'dashboard',
    dark: true,
    open: async (page, locale) => {
      demoDashboard(locale);
      await page.goto('/');
      await expect(page.locator('[data-question-card]')).toHaveCount(2);
      await expect(page.getByRole('region', { name: tr(locale, 'dashboard.agents.title') }).getByRole('link', { name: /^WEB-52 / })).toBeVisible();
    },
  },
  {
    // the API reference (Stoplight), in English only
    name: 'api-docs',
    only: 'en',
    open: async (page) => {
      await answerOpenApiWithTheExampleServer(page);
      await page.goto('/api/docs');
      await expect(page.getByText('werkbuch API').first()).toBeVisible();
      await expect(page.getByText(DOCS_API_SERVER).first()).toBeVisible();
    },
  },
];

for (const locale of ['de', 'en'] as const) {
  // project docs-screenshots-<locale> runs the group docs-<locale> (grep in playwright.config.ts)
  test.describe(`docs-${locale}`, () => {
    test.beforeAll(() => mkdirSync(path.join(OUT, locale), { recursive: true }));
    test.beforeEach(async ({ page }) => {
      await page.clock.setFixedTime(new Date(NOW));
    });

    for (const shot of SHOTS.filter((shot) => !shot.only || shot.only === locale)) {
      test(shot.name, async ({ page }) => {
        for (const theme of shot.dark ? (['light', 'dark'] as const) : (['light'] as const)) {
          await page.emulateMedia({ colorScheme: theme });
          await shot.open(page, locale);
          // nothing loads any more, the fonts are in, neither a toast nor the banner of paused live updates stands
          await expect(page.locator('[aria-busy="true"]')).toHaveCount(0);
          await page.evaluate(() => document.fonts.ready);
          await expect(page.locator('.animate-toast-in')).toHaveCount(0);
          await expect(page.getByText(tr(locale, 'shell.live.paused_title'))).toHaveCount(0);
          expect(await page.locator('body').innerText(), `the shot ${shot.name} names the host of DDEV`).not.toContain(DEV_HOST);
          await page.screenshot({
            path: path.join(OUT, locale, theme === 'light' ? `${shot.name}.png` : `${shot.name}-dark.png`),
            animations: 'disabled',
            caret: 'hide',
          });
        }
      });
    }
  });
}
