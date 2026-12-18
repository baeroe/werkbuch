/*
 * The projects of a bot, kept at the bot (WEBU-273), against a small fake server: the line of the bot card, the dialog
 * with all projects or a selection (archived projects not listed) and the role, what it saves, and a dialog that could
 * not load. The keyboard flow runs in e2e/tests/settings-organization.spec.ts.
 */

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode, Ref } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { currentToasts, resetToasts } from '@/components/ui/toast';
import { mockApi, type MockApi, type MockRoute } from '@/test/api';
import { list, mara, organization, person, project } from '@/test/fixtures';
import type { BotProjects, Project, User } from '@/types';
import { OrgSettings } from '../OrgSettings';

vi.mock('@inertiajs/react', () => ({
  usePage: () => ({ props: { auth: { user: mara, permissions: [] }, organization }, url: '/settings/bots' }),
  Link: ({ href, children, ref, ...rest }: { href: string; children: ReactNode; ref?: Ref<HTMLAnchorElement> }) => (
    <a href={href} ref={ref} {...rest}>
      {children}
    </a>
  ),
  router: { reload: vi.fn(), visit: vi.fn(), on: () => () => {} },
}));

const bot = (id: string, name: string, changes: Partial<User> = {}): User => ({ ...person(id, name, id.slice(2)), type: 'bot', email: null, owner_id: 'u_mara', ...changes });
const kira = bot('u_kira', 'Kira');
const lotse = bot('u_lotse', 'Lotse', { all_projects: true });
const gone = bot('u_gone', 'Waise', { disabled_at: '2026-10-01T10:00:00.000Z' });

const web = project('WEB', 'admin', { name: 'Website' });
const ops = project('OPS', 'admin', { name: 'Betrieb' });
const old = project('OLD', 'admin', { name: 'Archiv', archived_at: '2026-10-01T10:00:00.000Z' });

let api: MockApi | undefined;

function renderBots({ projects = [web, ops, old], stored = { all: false, role: 'member', project_ids: [web.id] } as BotProjects, routes = {} }: { projects?: Project[]; stored?: BotProjects; routes?: Record<string, MockRoute> } = {}) {
  api = mockApi({
    'GET /api/v1/organization': () => ({ body: { data: organization } }),
    'GET /api/v1/projects': () => ({ body: list(projects) }),
    'GET /api/v1/users': (_body, requested) => ({ body: list(requested.searchParams.get('filter[type]') === 'person' ? [mara] : [kira, lotse, gone]) }),
    'GET /api/v1/tokens': () => ({ body: list([]) }),
    'GET /api/v1/runners': () => ({ body: list([]) }),
    'GET /api/v1/bots/u_kira/agent': () => ({ body: { data: { bot_id: 'u_kira', enabled: false, runner_ids: [], cli: 'claude', model: 'sonnet', models: {}, updated_at: null } } }),
    'GET /api/v1/bots/u_lotse/agent': () => ({ body: { data: { bot_id: 'u_lotse', enabled: false, runner_ids: [], cli: 'claude', model: 'sonnet', models: {}, updated_at: null } } }),
    'GET /api/v1/bots/u_kira/projects': () => ({ body: { data: stored } }),
    'PUT /api/v1/bots/u_kira/projects': (body: unknown) => ({ body: { data: body } }),
    ...routes,
  });
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })}>
      <OrgSettings section="bots" />
    </QueryClientProvider>,
  );
}

const card = async (name: string) => (await screen.findAllByRole('article')).find((entry) => entry.getAttribute('aria-labelledby') && entry.textContent!.includes(name))!;
const puts = () => api!.calls.filter((call) => call.method === 'PUT' && call.url === '/api/v1/bots/u_kira/projects');

afterEach(() => {
  api?.restore();
  api = undefined;
  act(() => resetToasts());
});

describe('the projects of a bot', () => {
  it('says on the card whether the bot is in all projects, and offers the choice only for an active bot', async () => {
    renderBots();

    expect((await card('Kira')).textContent).toContain('ProjekteAusgewählte Projekte');
    expect((await card('Lotse')).textContent).toContain('ProjekteAlle Projekte, auch künftige');
    expect(within(await card('Kira')).getByRole('button', { name: 'Projekte wählen für Kira' })).toBeTruthy();
    expect(within(await card('Waise')).queryByRole('button', { name: /Projekte wählen/ })).toBeNull();
  });

  it('saves exactly the ticked projects with the role, and leaves archived ones out', async () => {
    const user = userEvent.setup();
    renderBots();

    await user.click(within(await card('Kira')).getByRole('button', { name: 'Projekte wählen für Kira' }));
    const dialog = await screen.findByRole('dialog', { name: 'Projekte von Kira' });
    // by name, without the archived project, the stored ones ticked
    const boxes = within(dialog).getAllByRole('checkbox');
    expect(boxes.map((box) => box.closest('label')?.textContent ?? box.getAttribute('aria-label') ?? box.parentElement?.textContent)).toEqual(['OPS Betrieb', 'WEB Website']);
    expect(within(dialog).getByRole('checkbox', { name: 'WEB Website' }).getAttribute('aria-checked')).toBe('true');
    expect(within(dialog).getByRole('checkbox', { name: 'OPS Betrieb' }).getAttribute('aria-checked')).toBe('false');

    await user.click(within(dialog).getByRole('checkbox', { name: 'OPS Betrieb' }));
    await user.click(within(dialog).getByRole('checkbox', { name: 'WEB Website' }));
    await user.click(within(dialog).getByRole('combobox', { name: /Rolle in den Projekten/ }));
    await user.click(await screen.findByRole('option', { name: 'Viewer' }));
    await user.click(within(dialog).getByRole('button', { name: /Speichern/ }));

    await waitFor(() => expect(puts()[0]?.body).toEqual({ all: false, role: 'viewer', project_ids: [ops.id] }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(currentToasts().some((entry) => entry.title === 'Projekte von Kira gespeichert')).toBe(true);
  });

  it('puts the bot in all projects without a list', async () => {
    const user = userEvent.setup();
    renderBots();

    await user.click(within(await card('Kira')).getByRole('button', { name: 'Projekte wählen für Kira' }));
    const dialog = await screen.findByRole('dialog', { name: 'Projekte von Kira' });
    await user.click(within(dialog).getByRole('switch', { name: 'Alle Projekte, auch künftige' }));
    expect(within(dialog).queryByRole('group', { name: 'Projekte' })).toBeNull();
    await user.click(within(dialog).getByRole('button', { name: /Speichern/ }));

    await waitFor(() => expect(puts()[0]?.body).toEqual({ all: true, role: 'member', project_ids: [] }));
  });

  it('says when there is no project yet', async () => {
    const user = userEvent.setup();
    renderBots({ projects: [old], stored: { all: false, role: 'member', project_ids: [] } });

    await user.click(within(await card('Kira')).getByRole('button', { name: 'Projekte wählen für Kira' }));
    expect(await screen.findByText('Es gibt noch kein Projekt.')).toBeTruthy();
  });

  it('says when the projects of the bot could not be loaded', async () => {
    const user = userEvent.setup();
    renderBots({ routes: { 'GET /api/v1/bots/u_kira/projects': () => ({ status: 503, body: { type: 'about:blank', title: 'x', status: 503, reason: 'service_unavailable' } }) } });

    await user.click(within(await card('Kira')).getByRole('button', { name: 'Projekte wählen für Kira' }));
    expect(await screen.findByText(/Die Projekte des Bots konnten nicht geladen werden/)).toBeTruthy();
  });
});
