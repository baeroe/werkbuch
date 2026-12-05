import type { Page } from '@playwright/test';
import { expect, test } from '../fixtures';
import { api, arrowTo, pressMod, runId, tabTo, tr, variant } from '../helpers';

// Settings → MCP servers (spec MCP-Server 4) as the e2e person (Erik Ende, org admin), in English: one server of each
// kind is created and changed with the keyboard only. werkbuch never calls the address or starts the command, so the
// addresses and packages are made up. The servers are named `E2E …` and go in `finally`.

const label = (key: string, params: Record<string, string | number> = {}) => tr('en', key, params);
const name = (what: string) => `E2E ${variant()} ${runId()} ${what}`;
const slug = (what: string) => `e2e-${variant()}-${runId()}-${what}`.toLowerCase();

type Stored = { id: string; name: string; value_names: string[]; args: string[] | null; url: string | null };

/** The servers of this test as the session reads them. */
async function storedServers(page: Page): Promise<Stored[]> {
  const response = await api(page, 'GET', '/api/v1/mcp-servers?per_page=100');
  return ((await response.json()) as { data: Stored[] }).data.filter((entry) => entry.name.startsWith(name('')));
}

/** Opens the form of a new server from the header of the section. */
async function openNew(page: Page) {
  await tabTo(page, page.getByRole('button', { name: label('settings.mcp_servers.create') }).first(), { max: 80 });
  await page.keyboard.press('Enter');
  const dialog = page.getByRole('dialog', { name: label('settings.mcp_servers.dialog.new_title') });
  await expect(dialog).toBeVisible();
  return dialog;
}

/** Opens the form of a server from its card. */
async function openEdit(page: Page, title: string) {
  await tabTo(page, page.getByRole('button', { name: label('settings.mcp_servers.edit_named', { name: title }) }), { max: 80 });
  await page.keyboard.press('Enter');
  const dialog = page.getByRole('dialog', { name: label('settings.mcp_servers.dialog.edit_title', { name: title }) });
  await expect(dialog).toBeVisible();
  return dialog;
}

test('creates and changes an HTTP and a local MCP server with the keyboard', async ({ page, allowedErrors }) => {
  // the change of the package without the value again is refused on purpose (422)
  allowedErrors.push(/status of 422 .*\/api\/v1\/mcp-servers\//);
  const http = name('http');
  const local = name('local');
  try {
    await page.goto('/settings/mcp-servers');
    await expect(page.getByRole('heading', { level: 2, name: label('settings.org.section.mcp_servers') })).toBeVisible();

    // HTTP: name, short name, address and one header
    let dialog = await openNew(page);
    await expect(dialog.getByText(label('settings.mcp_servers.dialog.readable.title'))).toBeVisible();
    await tabTo(page, dialog.getByRole('textbox', { name: label('settings.mcp_servers.dialog.name'), exact: true }));
    await page.keyboard.type(http);
    await tabTo(page, dialog.getByRole('textbox', { name: label('settings.mcp_servers.slug') }));
    await page.keyboard.type(slug('http'));
    await tabTo(page, dialog.getByRole('textbox', { name: label('settings.mcp_servers.dialog.url') }));
    await page.keyboard.type('https://mcp.shop.example.com/mcp');
    await tabTo(page, dialog.getByRole('button', { name: label('settings.mcp_servers.dialog.add_header') }));
    await page.keyboard.press('Enter');
    await tabTo(page, dialog.getByRole('textbox', { name: label('settings.mcp_servers.dialog.value_name', { n: 1 }) }), { backwards: true });
    await page.keyboard.type('Authorization');
    await page.keyboard.press('Tab');
    await page.keyboard.type('Bearer e2e-lesend-123456');
    await pressMod(page, 'Enter');
    await expect(dialog).toHaveCount(0);
    const httpCard = page.getByRole('article', { name: http });
    await expect(httpCard).toContainText('mcp.shop.example.com');
    await expect(httpCard.getByRole('list', { name: label('settings.mcp_servers.headers') })).toContainText('Authorization');
    await expect(page.locator('body')).not.toContainText('e2e-lesend-123456');

    // local: the kind, command, arguments one per line and a variable
    dialog = await openNew(page);
    await tabTo(page, dialog.getByRole('textbox', { name: label('settings.mcp_servers.dialog.name'), exact: true }));
    await page.keyboard.type(local);
    await tabTo(page, dialog.getByRole('textbox', { name: label('settings.mcp_servers.slug') }));
    await page.keyboard.type(slug('local'));
    // the kinds are one stop of Tab, the arrows move between them
    await tabTo(page, dialog.getByRole('button', { name: label('settings.mcp_servers.kind.http') }));
    await arrowTo(page, dialog.getByRole('button', { name: label('settings.mcp_servers.kind.local') }), 'ArrowRight');
    await page.keyboard.press('Space');
    await expect(dialog.getByText(label('settings.mcp_servers.dialog.local_note'))).toBeVisible();
    await tabTo(page, dialog.getByRole('textbox', { name: label('settings.mcp_servers.command') }));
    await page.keyboard.type('npx');
    await tabTo(page, dialog.getByRole('textbox', { name: label('settings.mcp_servers.dialog.args') }));
    await page.keyboard.type('-y');
    await page.keyboard.press('Enter');
    await page.keyboard.type('@example/stats-mcp@1.2.3');
    await tabTo(page, dialog.getByRole('button', { name: label('settings.mcp_servers.dialog.add_env') }));
    await page.keyboard.press('Enter');
    await tabTo(page, dialog.getByRole('textbox', { name: label('settings.mcp_servers.dialog.value_name', { n: 1 }) }), { backwards: true });
    await page.keyboard.type('STATS_KEY');
    await page.keyboard.press('Tab');
    await page.keyboard.type('e2e-stats-schluessel');
    await pressMod(page, 'Enter');
    await expect(dialog).toHaveCount(0);
    const localCard = page.getByRole('article', { name: local });
    await expect(localCard).toContainText('npx');
    await expect(localCard.getByRole('list', { name: label('settings.mcp_servers.env') })).toContainText('STATS_KEY');

    // change the HTTP server: a new name, the header without its value keeps it
    dialog = await openEdit(page, http);
    await expect(dialog.getByLabel(label('settings.mcp_servers.dialog.value', { n: 1 }))).toHaveValue('');
    await tabTo(page, dialog.getByRole('textbox', { name: label('settings.mcp_servers.dialog.name'), exact: true }));
    await page.keyboard.press('End');
    await page.keyboard.type(' 2');
    await pressMod(page, 'Enter');
    await expect(dialog).toHaveCount(0);
    await expect(page.getByRole('article', { name: `${http} 2` })).toBeVisible();

    // change the local server: a new version of the package is a new target, so the variable needs its value again
    dialog = await openEdit(page, local);
    await tabTo(page, dialog.getByRole('textbox', { name: label('settings.mcp_servers.dialog.args') }));
    await page.keyboard.press('ControlOrMeta+a');
    await page.keyboard.type('-y');
    await page.keyboard.press('Enter');
    await page.keyboard.type('@example/stats-mcp@1.2.4');
    await pressMod(page, 'Enter');
    await expect(dialog.getByText(tr('en', 'field.mcp_server.value_again'))).toBeVisible();
    await tabTo(page, dialog.getByLabel(label('settings.mcp_servers.dialog.value', { n: 1 })));
    await page.keyboard.type('e2e-stats-neu');
    await pressMod(page, 'Enter');
    await expect(dialog).toHaveCount(0);

    const servers = await storedServers(page);
    expect(servers.find((entry) => entry.name === `${http} 2`)).toMatchObject({ url: 'https://mcp.shop.example.com/mcp', value_names: ['Authorization'] });
    expect(servers.find((entry) => entry.name === local)).toMatchObject({ args: ['-y', '@example/stats-mcp@1.2.4'], value_names: ['STATS_KEY'] });
    expect(JSON.stringify(servers)).not.toContain('e2e-stats');
  } finally {
    for (const server of await storedServers(page)) await api(page, 'DELETE', `/api/v1/mcp-servers/${server.id}`);
  }
});
