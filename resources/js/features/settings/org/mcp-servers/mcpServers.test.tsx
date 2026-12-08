/*
 * Settings → MCP-Server (spec MCP-Server 4, org admins) against a small fake server (`mockApi`): the cards (never a
 * value), creating a server of each kind, changing one without seeing or resending its stored values, the refusals of
 * the server at their field and row, removing with undo, members and loading. The flow with the keyboard against a real
 * server runs in e2e/tests/mcp-servers.spec.ts.
 */

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode, Ref } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { McpServerInput } from '@/api/mcpServers';
import { currentToasts, dismissToast, resetToasts, runToastAction } from '@/components/ui/toast';
import { useShortcut } from '@/lib/shortcuts/useShortcut';
import { canUndo, undoLatest } from '@/lib/undo';
import { mockApi, type MockApi, type MockRoute } from '@/test/api';
import { lene, list, mara, organization } from '@/test/fixtures';
import type { McpServer, User } from '@/types';
import { OrgSettings } from '../OrgSettings';

let signedIn: User = mara;

vi.mock('@inertiajs/react', () => ({
  usePage: () => ({ props: { auth: { user: signedIn, permissions: [] }, organization }, url: '/settings/mcp-servers' }),
  Link: ({ href, children, ref, ...rest }: { href: string; children: ReactNode; ref?: Ref<HTMLAnchorElement> }) => (
    <a href={href} ref={ref} {...rest}>
      {children}
    </a>
  ),
  router: { reload: vi.fn(), visit: vi.fn(), on: () => () => {} },
}));

/* -------------------------------------------------------------------------- data */

const server = (overrides: Partial<McpServer> = {}): McpServer => ({
  id: 'mcp_1',
  name: 'Shop-Admin',
  slug: 'shop-admin',
  kind: 'http',
  active: true,
  host: 'admin.shop.example.com',
  url: 'https://admin.shop.example.com/mcp',
  command: null,
  args: null,
  value_names: ['Authorization'],
  created_by: 'u_mara',
  created_at: '2026-10-02T08:30:00.000Z',
  updated_at: '2026-10-02T08:30:00.000Z',
  ...overrides,
});
const local = server({ id: 'mcp_2', name: 'Analyse', slug: 'analyse', kind: 'local', active: false, host: null, url: null, command: 'npx', args: ['-y', '@example/analyse-mcp@1.2.3'], value_names: ['ANALYSE_KEY'] });

const problem = (status: number, reason: string, extra: Record<string, unknown> = {}) => ({ status, body: { type: 'about:blank', title: reason, status, reason, ...extra } });
const invalid = (errors: Record<string, string[]>) => problem(422, 'validation_failed', { detail: 'Die Eingaben sind nicht gültig.', errors });
const unavailable = () => problem(503, 'service_unavailable', { detail: 'Der Server ist gerade nicht erreichbar.' });

/* ---------------------------------------------------------------------- the server */

let api: MockApi | undefined;
let stored: McpServer[] = [];

function renderSection(overrides: Record<string, MockRoute> = {}, servers: McpServer[] = [server(), local]) {
  stored = [...servers];
  const save = (body: unknown, id: string): McpServer => {
    const input = body as Omit<McpServerInput, 'id'>;
    const values = input.headers ?? input.env ?? [];
    const saved = server({ ...input, id, host: input.url ? new URL(input.url).host : null, value_names: values.map((value) => value.name) });
    stored = stored.some((entry) => entry.id === id) ? stored.map((entry) => (entry.id === id ? saved : entry)) : [...stored, saved];
    return saved;
  };
  api = mockApi({
    'GET /api/v1/projects': () => ({ body: list([]) }),
    'GET /api/v1/organization': () => ({ body: { data: organization } }),
    'GET /api/v1/mcp-servers': () => ({ body: list(stored) }),
    'POST /api/v1/mcp-servers': (body) => ({ status: 201, body: { data: save(body, 'mcp_new') } }),
    ...Object.fromEntries(
      stored.flatMap((entry) => [
        [`PUT /api/v1/mcp-servers/${entry.id}`, (body: unknown) => ({ body: { data: save(body, entry.id) } })],
        [`DELETE /api/v1/mcp-servers/${entry.id}`, () => ({ status: 204 })],
      ]),
    ),
    ...overrides,
  });
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <Undo />
      <OrgSettings section="mcp-servers" />
    </QueryClientProvider>,
  );
}

/** ⌘Z of the shell. */
function Undo() {
  useShortcut('shell.undo', () => undoLatest(), { when: canUndo });
  return null;
}

const calls = (method: string, path: string) => api!.calls.filter((call) => call.method === method && call.url === path);
const cardOf = (name: string) => screen.findByRole('article', { name });
const toastNamed = (title: string) => currentToasts().find((entry) => entry.title === title);

async function openNew(user: ReturnType<typeof userEvent.setup>) {
  await cardOf('Shop-Admin');
  await user.click(screen.getByRole('button', { name: 'MCP-Server anlegen' }));
  return screen.findByRole('dialog', { name: 'Neuer MCP-Server' });
}

afterEach(() => {
  api?.restore();
  api = undefined;
  signedIn = mara;
  act(() => resetToasts());
});

/* -------------------------------------------------------------------------- tests */

describe('MCP-Server', () => {
  it('sits in the group "Betrieb" after Agenten', async () => {
    renderSection();
    const nav = screen.getByRole('navigation', { name: 'Bereiche der Einstellungen' });
    const links = within(nav).getAllByRole('link').map((link) => link.textContent);
    expect(links.slice(links.indexOf('Agenten'))).toEqual(['Agenten', 'MCP-Server', 'Skills', 'System']);
    expect(await screen.findByRole('heading', { level: 2, name: 'MCP-Server' })).toBeTruthy();
  });

  it('shows each server with its state, kind, short name, host or command and the names of its values', async () => {
    renderSection();
    const http = await cardOf('Shop-Admin');
    expect(within(http).getByText('Aktiv')).toBeTruthy();
    expect(within(http).getByText('HTTP')).toBeTruthy();
    expect(within(http).getByText('shop-admin')).toBeTruthy();
    expect(within(http).getByText('admin.shop.example.com')).toBeTruthy();
    expect(within(within(http).getByRole('list', { name: 'Header' })).getByText('Authorization')).toBeTruthy();
    // the card names the host, never the whole address
    expect(within(http).queryByText('https://admin.shop.example.com/mcp')).toBeNull();

    const analyse = await cardOf('Analyse');
    expect(within(analyse).getByText('Aus')).toBeTruthy();
    expect(within(analyse).getByText('Lokal')).toBeTruthy();
    expect(within(analyse).getByText('npx')).toBeTruthy();
    expect(within(within(analyse).getByRole('list', { name: 'Umgebungsvariablen' })).getByText('ANALYSE_KEY')).toBeTruthy();
  });

  it('leaves out the row of values of a server without any', async () => {
    renderSection({}, [server({ value_names: [] })]);
    const card = await cardOf('Shop-Admin');
    expect(within(card).queryByRole('list')).toBeNull();
  });

  it('creates an HTTP server with a header, with the keyboard', async () => {
    const user = userEvent.setup();
    renderSection();
    const form = await openNew(user);
    expect(within(form).getByText('Agenten können den Schlüssel lesen.')).toBeTruthy();
    expect(within(form).queryByText(/mit dessen Rechten/)).toBeNull();

    await user.type(within(form).getByRole('textbox', { name: 'Name' }), 'Wetter');
    await user.type(within(form).getByRole('textbox', { name: 'Kurzname' }), 'wetter');
    expect(within(form).getByText(/mcp__wetter__…/)).toBeTruthy();
    await user.type(within(form).getByRole('textbox', { name: 'Adresse' }), 'https://wetter.example.com/mcp');
    await user.click(within(form).getByRole('button', { name: 'Header hinzufügen' }));
    await user.type(within(form).getByRole('textbox', { name: 'Name 1' }), 'Authorization');
    await user.type(within(form).getByLabelText('Wert 1'), 'Bearer geheim-123456');
    // an empty row is no entry
    await user.click(within(form).getByRole('button', { name: 'Header hinzufügen' }));
    await user.keyboard('{Control>}{Enter}{/Control}');

    await waitFor(() => expect(calls('POST', '/api/v1/mcp-servers')).toHaveLength(1));
    expect(calls('POST', '/api/v1/mcp-servers')[0].body).toEqual({
      name: 'Wetter',
      slug: 'wetter',
      kind: 'http',
      active: true,
      url: 'https://wetter.example.com/mcp',
      headers: [{ name: 'Authorization', value: 'Bearer geheim-123456' }],
      command: null,
      args: null,
      env: null,
    });
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(toastNamed('MCP-Server „Wetter“ gespeichert')).toBeDefined();
    expect(await cardOf('Wetter')).toBeTruthy();
    expect(document.body.innerHTML).not.toContain('geheim-123456');
  });

  it('creates a local server with arguments line by line and a variable, and says what local means', async () => {
    const user = userEvent.setup();
    renderSection();
    const form = await openNew(user);
    await user.type(within(form).getByRole('textbox', { name: 'Name' }), 'Karten');
    await user.type(within(form).getByRole('textbox', { name: 'Kurzname' }), 'karten');
    await user.click(within(form).getByRole('button', { name: 'Lokal' }));
    expect(within(form).getByText(/mit dessen Rechten/)).toBeTruthy();
    expect(within(form).queryByRole('textbox', { name: 'Adresse' })).toBeNull();
    await user.type(within(form).getByRole('textbox', { name: 'Befehl' }), 'npx');
    await user.type(within(form).getByRole('textbox', { name: 'Argumente' }), '-y{Enter}{Enter}@example/karten-mcp@2.0.1');
    await user.click(within(form).getByRole('button', { name: 'Variable hinzufügen' }));
    await user.type(within(form).getByRole('textbox', { name: 'Name 1' }), 'KARTEN_KEY');
    await user.type(within(form).getByLabelText('Wert 1'), 'karten-schluessel');
    await user.click(within(form).getByRole('switch', { name: /Aktiv/ }));
    await user.click(within(form).getByRole('button', { name: 'Server anlegen' }));

    await waitFor(() => expect(calls('POST', '/api/v1/mcp-servers')).toHaveLength(1));
    expect(calls('POST', '/api/v1/mcp-servers')[0].body).toEqual({
      name: 'Karten',
      slug: 'karten',
      kind: 'local',
      active: false,
      url: null,
      headers: null,
      command: 'npx',
      args: ['-y', '@example/karten-mcp@2.0.1'],
      env: [{ name: 'KARTEN_KEY', value: 'karten-schluessel' }],
    });
  });

  it('changes a server without showing its stored values and keeps them when left empty', async () => {
    const user = userEvent.setup();
    renderSection();
    await user.click(within(await cardOf('Analyse')).getByRole('button', { name: '„Analyse“ bearbeiten' }));
    const form = await screen.findByRole('dialog', { name: 'MCP-Server „Analyse“ bearbeiten' });
    // the kind is fixed: the other one cannot be chosen
    expect(within(form).getByRole('button', { name: 'HTTP' }).hasAttribute('disabled') || within(form).getByRole('button', { name: 'HTTP' }).getAttribute('aria-disabled') === 'true').toBe(true);
    expect(within(form).getByText('Die Art bleibt, wie sie angelegt wurde.')).toBeTruthy();
    expect(within(form).getByRole<HTMLTextAreaElement>('textbox', { name: 'Argumente' }).value).toBe('-y\n@example/analyse-mcp@1.2.3');
    expect(within(form).getByRole<HTMLInputElement>('textbox', { name: 'Name 1' }).value).toBe('ANALYSE_KEY');
    const value = within(form).getByLabelText<HTMLInputElement>('Wert 1');
    expect(value.value).toBe('');
    expect(value.placeholder).toBe('Gespeichert, leer behält ihn');

    const name = within(form).getByRole('textbox', { name: 'Name' });
    await user.clear(name);
    await user.type(name, 'Analyse neu');
    await user.click(within(form).getByRole('button', { name: 'Speichern' }));

    await waitFor(() => expect(calls('PUT', '/api/v1/mcp-servers/mcp_2')).toHaveLength(1));
    expect(calls('PUT', '/api/v1/mcp-servers/mcp_2')[0].body).toMatchObject({ name: 'Analyse neu', kind: 'local', env: [{ name: 'ANALYSE_KEY', value: null }], args: ['-y', '@example/analyse-mcp@1.2.3'] });
    expect(await cardOf('Analyse neu')).toBeTruthy();
  });

  it('removes a row and offers at most ten', async () => {
    const user = userEvent.setup();
    renderSection();
    await user.click(within(await cardOf('Shop-Admin')).getByRole('button', { name: '„Shop-Admin“ bearbeiten' }));
    const form = await screen.findByRole('dialog', { name: 'MCP-Server „Shop-Admin“ bearbeiten' });
    expect(within(form).getByRole<HTMLInputElement>('textbox', { name: 'Adresse' }).value).toBe('https://admin.shop.example.com/mcp');
    await user.click(within(form).getByRole('button', { name: 'Eintrag 1 entfernen' }));
    expect(within(form).queryByRole('textbox', { name: 'Name 1' })).toBeNull();

    const add = within(form).getByRole('button', { name: 'Header hinzufügen' });
    for (let i = 0; i < 10; i++) await user.click(add);
    expect(within(form).getByRole('textbox', { name: 'Name 10' })).toBeTruthy();
    expect(add.getAttribute('aria-disabled')).toBe('true');
    await user.click(add);
    expect(within(form).queryByRole('textbox', { name: 'Name 11' })).toBeNull();
  });

  it('says what is missing before it sends, and puts the focus there', async () => {
    const user = userEvent.setup();
    renderSection();
    const form = await openNew(user);
    const submit = within(form).getByRole('button', { name: 'Server anlegen' });

    await user.click(submit);
    expect(within(form).getByText('Gib dem Server einen Namen.')).toBeTruthy();
    expect(within(form).getByText('Gib dem Server einen Kurznamen.')).toBeTruthy();
    expect(within(form).getByText('Gib die Adresse des Servers ein.')).toBeTruthy();
    expect(document.activeElement).toBe(within(form).getByRole('textbox', { name: 'Name' }));

    await user.type(within(form).getByRole('textbox', { name: 'Name' }), 'Wetter');
    await user.click(submit);
    expect(document.activeElement).toBe(within(form).getByRole('textbox', { name: 'Kurzname' }));
    await user.type(within(form).getByRole('textbox', { name: 'Kurzname' }), 'wetter');
    await user.click(submit);
    expect(document.activeElement).toBe(within(form).getByRole('textbox', { name: 'Adresse' }));

    await user.click(within(form).getByRole('button', { name: 'Lokal' }));
    await user.click(submit);
    expect(within(form).getByText('Gib den Befehl ein, der den Server startet.')).toBeTruthy();
    expect(document.activeElement).toBe(within(form).getByRole('textbox', { name: 'Befehl' }));
    expect(calls('POST', '/api/v1/mcp-servers')).toHaveLength(0);
  });

  it('shows a refusal at its field and at the row that was sent in that place, and the rest on top', async () => {
    const user = userEvent.setup();
    renderSection({
      'PUT /api/v1/mcp-servers/mcp_1': () =>
        invalid({
          url: ['Die Adresse darf nicht auf diese werkbuch-Instanz zeigen.'],
          'headers.1.value': ['Das Ziel hat sich geändert: gib alle Werte neu ein.'],
          'headers.1.name': ['Diesen Namen gibt es doppelt.'],
          headers: ['Höchstens 10 Einträge aus Name und Wert.'],
          extra: ['Etwas anderes stimmt nicht.'],
        }),
    });
    await user.click(within(await cardOf('Shop-Admin')).getByRole('button', { name: '„Shop-Admin“ bearbeiten' }));
    const form = await screen.findByRole('dialog', { name: 'MCP-Server „Shop-Admin“ bearbeiten' });
    // an empty row first: it is not sent, so the second row sent is the third of the form
    await user.click(within(form).getByRole('button', { name: 'Header hinzufügen' }));
    await user.click(within(form).getByRole('button', { name: 'Header hinzufügen' }));
    await user.type(within(form).getByRole('textbox', { name: 'Name 3' }), 'X-Team');
    await user.click(within(form).getByRole('button', { name: 'Speichern' }));

    expect(await within(form).findByText('Die Adresse darf nicht auf diese werkbuch-Instanz zeigen.')).toBeTruthy();
    expect(calls('PUT', '/api/v1/mcp-servers/mcp_1')[0].body).toMatchObject({ headers: [{ name: 'Authorization', value: null }, { name: 'X-Team', value: null }] });
    expect(within(form).getByLabelText('Wert 3').getAttribute('aria-invalid')).toBe('true');
    expect(within(form).getByRole('textbox', { name: 'Name 3' }).getAttribute('aria-invalid')).toBe('true');
    expect(within(form).getByLabelText('Wert 1').getAttribute('aria-invalid')).toBeNull();
    expect(within(form).getByLabelText('Wert 2').getAttribute('aria-invalid')).toBeNull();
    expect(within(form).getByText('Höchstens 10 Einträge aus Name und Wert.')).toBeTruthy();
    expect(within(form).getByText('Etwas anderes stimmt nicht.')).toBeTruthy();
  });

  it('tells a failed server in a toast and sends the form as it is by then', async () => {
    const user = userEvent.setup();
    let answer: () => ReturnType<MockRoute> = unavailable;
    renderSection({ 'POST /api/v1/mcp-servers': () => answer() });
    const form = await openNew(user);
    await user.type(within(form).getByRole('textbox', { name: 'Name' }), 'Wetter');
    await user.type(within(form).getByRole('textbox', { name: 'Kurzname' }), 'wetter');
    await user.type(within(form).getByRole('textbox', { name: 'Adresse' }), 'https://wetter.example.com/mcp');
    await user.click(within(form).getByRole('button', { name: 'Server anlegen' }));
    await waitFor(() => expect(toastNamed('MCP-Server nicht gespeichert')?.description).toBe('Der Server ist gerade nicht erreichbar.'));
    expect(within(form).queryByText('Der Server ist gerade nicht erreichbar.')).toBeNull();

    await user.type(within(form).getByRole('textbox', { name: 'Name' }), ' 2');
    answer = () => ({ status: 201, body: { data: server({ id: 'mcp_new', name: 'Wetter 2' }) } });
    act(() => runToastAction(toastNamed('MCP-Server nicht gespeichert')!.id));
    await waitFor(() => expect(calls('POST', '/api/v1/mcp-servers')).toHaveLength(2));
    expect(calls('POST', '/api/v1/mcp-servers')[1].body).toMatchObject({ name: 'Wetter 2' });
  });

  it('removes a server at once and brings it back with ⌘Z, or deletes it when the toast runs out', async () => {
    const user = userEvent.setup();
    renderSection();
    await user.click(within(await cardOf('Shop-Admin')).getByRole('button', { name: '„Shop-Admin“ löschen' }));
    expect(screen.queryByRole('article', { name: 'Shop-Admin' })).toBeNull();

    await user.keyboard('{Control>}z{/Control}');
    expect(await cardOf('Shop-Admin')).toBeTruthy();
    expect(calls('DELETE', '/api/v1/mcp-servers/mcp_1')).toHaveLength(0);

    await user.click(within(await cardOf('Shop-Admin')).getByRole('button', { name: '„Shop-Admin“ löschen' }));
    act(() => dismissToast(toastNamed('MCP-Server „Shop-Admin“ gelöscht')!.id));
    await waitFor(() => expect(calls('DELETE', '/api/v1/mcp-servers/mcp_1')).toHaveLength(1));
  });

  it('offers the first server in the empty state', async () => {
    const user = userEvent.setup();
    renderSection({}, []);
    expect(await screen.findByText('Noch kein MCP-Server')).toBeTruthy();
    const buttons = screen.getAllByRole('button', { name: 'MCP-Server anlegen' });
    await user.click(buttons[buttons.length - 1]);
    expect(await screen.findByRole('dialog', { name: 'Neuer MCP-Server' })).toBeTruthy();
  });

  it('says when the servers could not be loaded', async () => {
    renderSection({ 'GET /api/v1/mcp-servers': unavailable });
    expect(await screen.findByText('Die MCP-Server konnten nicht geladen werden')).toBeTruthy();
  });

  it('blocks members and loads nothing', async () => {
    signedIn = lene;
    renderSection();
    expect(await screen.findByText('Nur für Admins')).toBeTruthy();
    expect(calls('GET', '/api/v1/mcp-servers')).toEqual([]);
  });
});
