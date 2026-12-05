import type { Page } from '@playwright/test';
import { expect, test } from '../fixtures';
import { allEntries, api, createE2eProject, PEOPLE, removeE2eProject, runId, signedInContext, tabTo, tr, variant } from '../helpers';

// Project → Agents → MCP servers (spec MCP-Server 5, WEBU-136), in English: the e2e person (Erik Ende, org admin)
// switches a server on and off with the keyboard; the inbox person of the variant, admin of the project but not of the
// organisation, sees the server and who switches, and cannot switch. werkbuch never calls the address, so it is made
// up. The project `E2E …` and the server `E2E …` go in `finally`.

const label = (key: string, params: Record<string, string | number> = {}) => tr('en', key, params);
const name = (what: string) => `E2E ${variant()} ${runId()} ${what}`;

/** An active HTTP server of the organisation, made by the org admin. */
async function createServer(page: Page, what: string): Promise<{ id: string; name: string }> {
  const response = await api(page, 'POST', '/api/v1/mcp-servers', {
    name: name(what),
    slug: `e2e-${variant()}-${runId()}-${what}`.toLowerCase(),
    kind: 'http',
    active: true,
    url: 'https://mcp.shop.example.com/mcp',
    headers: [{ name: 'Authorization', value: 'Bearer e2e-123456' }],
    command: null,
    args: null,
    env: null,
  });
  expect(response.status(), await response.text()).toBe(201);
  return ((await response.json()) as { data: { id: string; name: string } }).data;
}

/** Whether the project has the server switched on, as the server holds it. */
async function enabled(page: Page, projectId: string, serverId: string): Promise<boolean | undefined> {
  const response = await api(page, 'GET', `/api/v1/projects/${projectId}/mcp-servers`);
  return ((await response.json()) as { data: { id: string; enabled: boolean }[] }).data.find((entry) => entry.id === serverId)?.enabled;
}

test('switches an MCP server on and off in a project with the keyboard', async ({ page }) => {
  const project = await createE2eProject(page, name('mcp switch'));
  const server = await createServer(page, 'switch');
  try {
    await page.goto(`/projects/${project.identifier}/settings/agents`);
    await expect(page.getByRole('heading', { level: 2, name: label('settings.project.agents.mcp.title') })).toBeVisible();
    await expect(page.getByText(label('settings.project.agents.mcp.description'))).toBeVisible();

    const toggle = page.getByRole('switch', { name: server.name });
    await tabTo(page, toggle, { max: 150 });
    await page.keyboard.press('Space');
    await expect(page.getByText(label('settings.project.agents.mcp.switched_on', { name: server.name }))).toBeVisible();
    await expect(toggle).toBeChecked();
    await expect(toggle).toBeFocused();
    expect(await enabled(page, project.id, server.id)).toBe(true);

    await page.keyboard.press('Space');
    await expect(page.getByText(label('settings.project.agents.mcp.switched_off', { name: server.name }))).toBeVisible();
    await expect(toggle).not.toBeChecked();
    expect(await enabled(page, project.id, server.id)).toBe(false);
  } finally {
    await api(page, 'DELETE', `/api/v1/mcp-servers/${server.id}`);
    await removeE2eProject(page, project.identifier);
  }
});

test('shows a project admin the MCP servers of the project without letting them switch', async ({ page, browser }) => {
  const project = await createE2eProject(page, name('mcp read'));
  const server = await createServer(page, 'read');
  const inbox = PEOPLE.inbox[variant()]!;
  const person = (await allEntries(page, 'users')).find((entry) => entry.email === inbox.email) as { id: string };
  const added = await api(page, 'POST', `/api/v1/projects/${project.id}/members`, { user_id: person.id, role: 'admin' });
  expect(added.status(), await added.text()).toBe(201);
  const on = await api(page, 'PUT', `/api/v1/projects/${project.id}/mcp-servers`, { mcp_server_ids: [server.id] });
  expect(on.status(), await on.text()).toBe(200);
  const other = await signedInContext(browser, inbox);
  try {
    await other.page.goto(`/projects/${project.identifier}/settings/agents`);
    const card = other.page.getByRole('region', { name: label('settings.project.agents.mcp.title') });
    await expect(card.getByText(label('settings.project.agents.mcp.who'))).toBeVisible();
    await expect(card.getByText(server.name).first()).toBeVisible();
    await expect(card.getByText('mcp.shop.example.com')).toBeVisible();
    const toggle = card.getByRole('switch', { name: server.name });
    await expect(toggle).toBeChecked();
    await expect(toggle).toBeDisabled();

    // nor through the API of the session
    const refused = await api(other.page, 'PUT', `/api/v1/projects/${project.id}/mcp-servers`, { mcp_server_ids: [] });
    expect(refused.status()).toBe(403);
    expect(await enabled(page, project.id, server.id)).toBe(true);
  } finally {
    await other.context.close();
    await api(page, 'DELETE', `/api/v1/mcp-servers/${server.id}`);
    await removeE2eProject(page, project.identifier);
  }
});
