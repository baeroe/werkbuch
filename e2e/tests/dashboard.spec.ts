import { expect, test } from '../fixtures';
import { api, createE2eAgentWorld, createE2eManager, createE2eProject, createItem, removeE2eProject, runId, tabTo, tr, variant } from '../helpers';

// The dashboard at / (WEBU-249) as the e2e person (Erik Ende), in English: a question answered there with the keyboard
// only leaves „To do“, an option with the action `close` closes its item (WEBU-258), a run a runner takes shows up in
// „Agents“ without a reload, and so do the round of the manager and what it did today (WEBU-261). Each test brings its project
// (`E2E …`, removed in `finally`); the agent test the world of the runs (`createE2eAgentWorld`, a bot of its own).

const label = (key: string, params: Record<string, string | number> = {}) => tr('en', key, params);
/** What the runner reports reaches the page live: the queue `live` of DDEV boots PHP for each job (`queue:listen`). */
const LIVE = { timeout: 20_000 };

test('answers a question on the dashboard with the keyboard only; the entry leaves', async ({ page }) => {
  await page.goto('/');
  const project = await createE2eProject(page, `E2E dashboard ${variant()} ${runId()}`);
  const { key } = await createItem(page, { project_id: project.id, title: `Newsletter block ${variant()} ${runId()}` });
  try {
    const me = ((await (await api(page, 'GET', '/api/v1/me')).json()) as { data: { id: string } }).data.id;
    const asked = await api(page, 'POST', `/api/v1/work-items/${key}/questions`, { addressee_id: me, summary: 'Ship the newsletter block?', options: [{ id: 'yes', label: 'Ship it' }, { id: 'no', label: 'Not yet' }] });
    expect(asked.status(), await asked.text()).toBe(201);

    // the question came live: no reload
    const todo = page.getByRole('region', { name: new RegExp(`^${label('dashboard.todo.title')}`) });
    const entry = todo.getByRole('listitem').filter({ has: page.getByRole('link', { name: new RegExp(`^${key} `) }) });
    await expect(entry).toBeVisible(LIVE);
    await expect(page.getByRole('link', { name: new RegExp(`^${label('shell.nav.dashboard')}, \\d+ to do$`) })).toBeVisible();

    await tabTo(page, entry.getByRole('button', { name: 'Ship it' }), { max: 120 });
    await page.keyboard.press('Enter');
    await expect(entry).toHaveCount(0);
    await expect(todo.getByRole('heading', { level: 2 })).toBeFocused();
  } finally {
    await removeE2eProject(page, project.identifier);
  }
});

test('closes the item when an option with the action close is picked on the dashboard', async ({ page }) => {
  await page.goto('/');
  const project = await createE2eProject(page, `E2E dashboard close ${variant()} ${runId()}`);
  const { key } = await createItem(page, { project_id: project.id, title: `Done already ${variant()} ${runId()}` });
  try {
    const me = ((await (await api(page, 'GET', '/api/v1/me')).json()) as { data: { id: string } }).data.id;
    const options = [{ id: 'close', label: 'Close it', action: 'close' }, { id: 'mine', label: 'I take it' }];
    const asked = await api(page, 'POST', `/api/v1/work-items/${key}/questions`, { addressee_id: me, summary: 'Done, close it?', options });
    expect(asked.status(), await asked.text()).toBe(201);

    const todo = page.getByRole('region', { name: new RegExp(`^${label('dashboard.todo.title')}`) });
    const entry = todo.getByRole('listitem').filter({ has: page.getByRole('link', { name: new RegExp(`^${key} `) }) });
    await entry.getByRole('button', { name: 'Close it' }).click(LIVE);
    await expect(entry).toHaveCount(0);
    const item = ((await (await api(page, 'GET', `/api/v1/work-items/${key}`)).json()) as { data: { closed_at: string | null } }).data;
    expect(item.closed_at).not.toBeNull();
  } finally {
    await removeE2eProject(page, project.identifier);
  }
});

test('shows a run of an agent on the dashboard as soon as a runner takes it', async ({ page }) => {
  // werkbuch queues the task a moment after the assignment (the consumer of the agents), like the specs of the runs
  test.setTimeout(240_000);
  const { bot, runner, item, cleanup } = await createE2eAgentWorld(page, 'dashboard', { bot: 'dashboard' });
  try {
    await page.goto('/');
    const agents = page.getByRole('region', { name: label('dashboard.agents.title') });
    const link = agents.getByRole('link', { name: new RegExp(`^${item.key} `) });
    await expect(page.getByRole('heading', { level: 1, name: label('dashboard.title') })).toBeVisible();
    await expect(link).toHaveCount(0);

    await runner.claim(item.id);
    await expect(link).toBeVisible(LIVE);
    // under its bot, with the runner it runs on
    const row = agents.getByRole('listitem').filter({ hasText: bot.name }).filter({ has: page.getByRole('link', { name: new RegExp(`^${item.key} `) }) });
    await expect(row).toContainText(runner.name);
  } finally {
    await cleanup();
  }
});

test('shows the next round of the manager, then its round and the bug it filed without a reload', async ({ page }) => {
  await page.goto('/');
  const project = await createE2eProject(page, `E2E dashboard manager ${variant()} ${runId()}`);
  let manager: Awaited<ReturnType<typeof createE2eManager>> | undefined;
  try {
    manager = await createE2eManager(page);
    const member = await api(page, 'POST', `/api/v1/projects/${project.id}/members`, { user_id: manager.id, role: 'member' });
    expect(member.status(), await member.text()).toBe(201);
    await page.goto('/');
    const row = page.getByRole('region', { name: label('dashboard.agents.title') }).getByRole('listitem').filter({ hasText: manager.name }).first();
    // any day (WEBU-296): 15 minutes after the round of createE2eManager is tomorrow after 23:45 of the organization, and next
    // year (a date without time) after 23:45 on 31 December; a digit still keeps out „Invalid Date“
    await expect(row.getByText(new RegExp(`^${label('dashboard.agents.manager.next', { when: '.*\\d.*' })}$`))).toBeVisible();
    await expect(row.getByText(new RegExp(`^${label('dashboard.agents.manager.today')}`))).toBeVisible();

    const round = await manager.queueRound();
    try {
      await expect(row.getByText(label('dashboard.agents.manager.round_waiting'))).toBeVisible(LIVE);
      const filed = await round.post('/api/v1/work-items', { data: { project_id: project.id, title: `Checkout fails ${variant()} ${runId()}` } });
      expect(filed.status(), await filed.text()).toBe(201);
      const { key } = ((await filed.json()) as { data: { key: string } }).data;
      const bug = row.getByRole('link', { name: key, exact: true });
      await expect(bug).toBeVisible(LIVE);
      await expect(bug).toHaveAttribute('href', `/items/${key}`);
    } finally {
      await round.dispose();
    }
  } finally {
    try {
      await manager?.cleanup();
    } finally {
      await removeE2eProject(page, project.identifier);
    }
  }
});
