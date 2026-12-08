/*
 * Settings → Skills (WEBU-169, org admins) against a small fake server (`mockApi`): the cards with state, version and an
 * open proposal, creating and changing a skill, its versions, an open proposal next to the valid version with approving,
 * taking it over with changes and rejecting with a reason, removing with undo, members and loading. The flows with the
 * keyboard against a real server run in e2e/tests/skills.spec.ts.
 */

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode, Ref } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { currentToasts, dismissToast, resetToasts, runToastAction } from '@/components/ui/toast';
import { useShortcut } from '@/lib/shortcuts/useShortcut';
import { canUndo, undoLatest } from '@/lib/undo';
import { expectLabelInName } from '@/test/a11y';
import { mockApi, type MockApi, type MockRoute } from '@/test/api';
import { lene, list, makeWorkItem, mara, organization } from '@/test/fixtures';
import type { Skill, SkillProposal, SkillVersion, User } from '@/types';
import { OrgSettings } from '../OrgSettings';

let signedIn: User = mara;

vi.mock('@inertiajs/react', () => ({
  usePage: () => ({ props: { auth: { user: signedIn, permissions: [] }, organization }, url: '/settings/skills' }),
  Link: ({ href, children, ref, ...rest }: { href: string; children: ReactNode; ref?: Ref<HTMLAnchorElement> }) => (
    <a href={href} ref={ref} {...rest}>
      {children}
    </a>
  ),
  router: { reload: vi.fn(), visit: vi.fn(), on: () => () => {} },
}));

/* -------------------------------------------------------------------------- data */

const bob: User = { ...mara, id: 'u_bob', name: 'Bob', handle: 'bob', type: 'bot', org_role: 'member' };

const skill = (overrides: Partial<Skill> = {}): Skill => ({
  id: 'sk_notes',
  name: 'release-notes',
  description: 'Wenn du Release-Notizen schreibst.',
  active: true,
  version: 2,
  created_by: 'u_mara',
  created_at: '2026-12-01T08:30:00.000Z',
  updated_at: '2026-12-02T08:30:00.000Z',
  ...overrides,
});
const notes = skill();
const checks = skill({ id: 'sk_checks', name: 'migration-check', description: 'Vor jeder Migration.', active: false, version: 1 });

const versionOf = (number: number, overrides: Partial<SkillVersion> = {}): SkillVersion => ({
  id: `v_${number}`,
  skill_id: 'sk_notes',
  version: number,
  author_id: 'u_mara',
  approved_by: null,
  created_at: `2026-12-0${number}T08:30:00.000Z`,
  ...overrides,
});

const proposal = (overrides: Partial<SkillProposal> = {}): SkillProposal => ({
  id: 'pr_notes',
  skill_id: 'sk_notes',
  name: null,
  description: 'Wenn du Release-Notizen oder ein Changelog schreibst.',
  reason: 'Ich habe die Notizen zweimal von Hand gebaut.',
  status: 'open',
  agent_run_id: 'run_1',
  work_item_id: 'i_web47',
  project_id: 'p_web',
  proposed_by: 'u_bob',
  decided_by: null,
  decided_at: null,
  decision_reason: null,
  created_at: '2026-12-07T10:00:00.000Z',
  updated_at: '2026-12-07T10:00:00.000Z',
  ...overrides,
});
const change = proposal();
const fresh = proposal({ id: 'pr_new', skill_id: null, name: 'pr-checkliste', description: 'Bevor du einen Pull Request öffnest.', work_item_id: null });

const problem = (status: number, reason: string, extra: Record<string, unknown> = {}) => ({ status, body: { type: 'about:blank', title: reason, status, reason, ...extra } });
const invalid = (errors: Record<string, string[]>) => problem(422, 'validation_failed', { detail: 'Die Eingaben sind nicht gültig.', errors });
const unavailable = () => problem(503, 'service_unavailable', { detail: 'Der Server ist gerade nicht erreichbar.' });

/* ---------------------------------------------------------------------- the server */

let api: MockApi | undefined;

function renderSection(overrides: Record<string, MockRoute> = {}, { skills = [notes, checks], proposals = [change, fresh] }: { skills?: Skill[]; proposals?: SkillProposal[] } = {}) {
  let stored = [...skills];
  const full = (entry: Skill): Skill => ({ ...entry, body: `# ${entry.name}\n\nSo geht es.` });
  api = mockApi({
    'GET /api/v1/projects': () => ({ body: list([]) }),
    'GET /api/v1/organization': () => ({ body: { data: organization } }),
    'GET /api/v1/users': () => ({ body: list([mara, bob]) }),
    'GET /api/v1/references': () => ({ body: { data: { items: [makeWorkItem({ id: 'i_web47', key: 'WEB-47', title: 'Release 2.4 vorbereiten' })], pages: [] } } }),
    'GET /api/v1/skills': () => ({ body: list(stored) }),
    'GET /api/v1/skill-proposals': () => ({ body: list(proposals) }),
    'POST /api/v1/skills': (body) => {
      const created = full(skill({ ...(body as Partial<Skill>), id: 'sk_new', version: 1 }));
      stored = [...stored, created];
      return { status: 201, body: { data: created } };
    },
    'GET /api/v1/skills/sk_notes/versions': () => ({ body: list([versionOf(2), versionOf(1, { author_id: 'u_bob', approved_by: 'u_mara' })]) }),
    'GET /api/v1/skills/sk_notes/versions/v_1': () => ({ body: { data: { ...versionOf(1), description: 'Alte Beschreibung.', body: 'Alter Text.' } } }),
    'GET /api/v1/skills/sk_notes/versions/v_2': () => ({ body: { data: { ...versionOf(2), description: notes.description, body: 'Neuer Text.' } } }),
    'POST /api/v1/skills/sk_notes/versions/v_1/restore': () => ({ body: { data: full(skill({ version: 3 })) } }),
    'GET /api/v1/skill-proposals/pr_notes': () => ({ body: { data: { ...change, body: 'Vorgeschlagener Text.' } } }),
    'GET /api/v1/skill-proposals/pr_new': () => ({ body: { data: { ...fresh, body: 'Checkliste für Pull Requests.' } } }),
    'POST /api/v1/skill-proposals/pr_notes/approve': () => ({ body: { data: full(skill({ version: 3 })) } }),
    'POST /api/v1/skill-proposals/pr_new/approve': () => ({ body: { data: full(skill({ id: 'sk_pr', name: 'pr-checkliste' })) } }),
    'POST /api/v1/skill-proposals/pr_notes/reject': (body) => ({ body: { data: { ...change, status: 'rejected', decision_reason: (body as { reason: string }).reason } } }),
    ...Object.fromEntries(
      skills.flatMap((entry) => [
        [`GET /api/v1/skills/${entry.id}`, () => ({ body: { data: full(stored.find((one) => one.id === entry.id)!) } })],
        [
          `PATCH /api/v1/skills/${entry.id}`,
          (body: unknown) => {
            const saved = full({ ...stored.find((one) => one.id === entry.id)!, ...(body as Partial<Skill>) });
            stored = stored.map((one) => (one.id === entry.id ? saved : one));
            return { body: { data: saved } };
          },
        ],
        [`DELETE /api/v1/skills/${entry.id}`, () => ({ status: 204 })],
      ]),
    ),
    ...overrides,
  });
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <Undo />
      <OrgSettings section="skills" />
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
const submit = (user: ReturnType<typeof userEvent.setup>) => user.keyboard('{Control>}{Enter}{/Control}');

async function openProposal(user: ReturnType<typeof userEvent.setup>, name: string) {
  await user.click(within(await cardOf(name)).getByRole('button', { name: `Vorschlag ansehen zu „${name}“` }));
  return screen.findByRole('dialog', { name: `Vorschlag für „${name}“` });
}

afterEach(() => {
  api?.restore();
  api = undefined;
  signedIn = mara;
  act(() => resetToasts());
});

/* -------------------------------------------------------------------------- tests */

describe('Skills: the catalog', () => {
  it('sits in the group "Betrieb" after MCP-Server', async () => {
    renderSection();
    const nav = screen.getByRole('navigation', { name: 'Bereiche der Einstellungen' });
    const links = within(nav).getAllByRole('link').map((link) => link.textContent);
    expect(links.slice(links.indexOf('MCP-Server'))).toEqual(['MCP-Server', 'Skills', 'System']);
    expect(await screen.findByRole('heading', { level: 2, name: 'Skills' })).toBeTruthy();
  });

  it('shows a proposed new skill on top, then each skill with its state, version and an open proposal', async () => {
    renderSection();
    const cards = await screen.findAllByRole('article');
    expect(cards.map((card) => within(card).getByRole('heading').textContent)).toEqual(['pr-checkliste', 'release-notes', 'migration-check']);
    expect(within(cards[0]).getByText('Vorgeschlagen')).toBeTruthy();
    expect(within(cards[0]).queryByRole('button', { name: /bearbeiten/ })).toBeNull();

    const active = await cardOf('release-notes');
    expect(within(active).getByText('Aktiv')).toBeTruthy();
    expect(within(active).getByText('Version 2')).toBeTruthy();
    expect(within(active).getByText('Offener Vorschlag')).toBeTruthy();
    expect(within(active).getByText('Wenn du Release-Notizen schreibst.')).toBeTruthy();

    // every named button holds the text it shows
    for (const button of within(active).getAllByRole('button')) expectLabelInName(button);
    expectLabelInName(within(cards[0]).getByRole('button'));

    const off = await cardOf('migration-check');
    expect(within(off).getByText('Abgeschaltet')).toBeTruthy();
    expect(within(off).queryByText('Offener Vorschlag')).toBeNull();
  });

  it('offers the first skill in the empty state', async () => {
    const user = userEvent.setup();
    renderSection({}, { skills: [], proposals: [] });
    expect(await screen.findByText('Noch kein Skill')).toBeTruthy();
    const buttons = screen.getAllByRole('button', { name: 'Skill anlegen' });
    await user.click(buttons[buttons.length - 1]);
    expect(await screen.findByRole('dialog', { name: 'Neuer Skill' })).toBeTruthy();
  });

  it('says when the skills could not be loaded', async () => {
    renderSection({ 'GET /api/v1/skill-proposals': unavailable });
    expect(await screen.findByText('Die Skills konnten nicht geladen werden')).toBeTruthy();
  });

  it('blocks members and loads nothing', async () => {
    signedIn = lene;
    renderSection();
    expect(await screen.findByText('Nur für Admins')).toBeTruthy();
    expect(calls('GET', '/api/v1/skills')).toEqual([]);
  });

  it('removes a skill at once and brings it back with ⌘Z, or deletes it when the toast runs out', async () => {
    const user = userEvent.setup();
    renderSection();
    await user.click(within(await cardOf('migration-check')).getByRole('button', { name: '„migration-check“ löschen' }));
    expect(screen.queryByRole('article', { name: 'migration-check' })).toBeNull();

    await user.keyboard('{Control>}z{/Control}');
    expect(await cardOf('migration-check')).toBeTruthy();
    expect(calls('DELETE', '/api/v1/skills/sk_checks')).toHaveLength(0);

    await user.click(within(await cardOf('migration-check')).getByRole('button', { name: '„migration-check“ löschen' }));
    act(() => dismissToast(toastNamed('Skill „migration-check“ gelöscht')!.id));
    await waitFor(() => expect(calls('DELETE', '/api/v1/skills/sk_checks')).toHaveLength(1));
  });
});

describe('Skills: the form', () => {
  it('creates a skill with the keyboard', async () => {
    const user = userEvent.setup();
    renderSection();
    await cardOf('release-notes');
    await user.click(screen.getByRole('button', { name: 'Skill anlegen' }));
    const form = await screen.findByRole('dialog', { name: 'Neuer Skill' });
    await user.type(within(form).getByRole('textbox', { name: 'Name' }), ' changelog ');
    await user.type(within(form).getByRole('textbox', { name: 'Beschreibung' }), 'Wenn du das Changelog pflegst.');
    await user.type(within(form).getByRole('textbox', { name: 'Text' }), 'Neueste Version oben.');
    await submit(user);

    await waitFor(() => expect(calls('POST', '/api/v1/skills')).toHaveLength(1));
    expect(calls('POST', '/api/v1/skills')[0].body).toEqual({ name: 'changelog', description: 'Wenn du das Changelog pflegst.', body: 'Neueste Version oben.', active: true });
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(toastNamed('Skill „changelog“ gespeichert')).toBeDefined();
    expect(await cardOf('changelog')).toBeTruthy();
  });

  it('keeps the fields of the form named when a skill is called like one of them', async () => {
    const user = userEvent.setup();
    renderSection({}, { skills: [skill({ id: 'sk_name', name: 'name' })], proposals: [] });
    await cardOf('name');
    await user.click(screen.getByRole('button', { name: 'Skill anlegen' }));
    const form = await screen.findByRole('dialog', { name: 'Neuer Skill' });
    await submit(user);
    expect(document.activeElement).toBe(within(form).getByRole('textbox', { name: 'Name' }));
  });

  it('says what is missing before it sends, and puts the focus there', async () => {
    const user = userEvent.setup();
    renderSection();
    await cardOf('release-notes');
    await user.click(screen.getByRole('button', { name: 'Skill anlegen' }));
    const form = await screen.findByRole('dialog', { name: 'Neuer Skill' });
    await submit(user);
    expect(within(form).getByText('Gib dem Skill einen Namen.')).toBeTruthy();
    expect(document.activeElement).toBe(within(form).getByRole('textbox', { name: 'Name' }));

    await user.type(within(form).getByRole('textbox', { name: 'Name' }), 'changelog');
    await submit(user);
    expect(within(form).getByText('Sag, wann ein Agent den Skill braucht.')).toBeTruthy();
    expect(document.activeElement).toBe(within(form).getByRole('textbox', { name: 'Beschreibung' }));

    await user.type(within(form).getByRole('textbox', { name: 'Beschreibung' }), 'Immer.');
    await submit(user);
    expect(within(form).getByText('Schreib den Text des Skills.')).toBeTruthy();
    expect(document.activeElement).toBe(within(form).getByRole('textbox', { name: 'Text' }));
    expect(calls('POST', '/api/v1/skills')).toHaveLength(0);
  });

  it('shows a refusal at its field, and the rest on top', async () => {
    const user = userEvent.setup();
    renderSection({ 'POST /api/v1/skills': () => invalid({ name: ['Den Namen gibt es schon.'], source: ['Etwas anderes.'] }) });
    await cardOf('release-notes');
    await user.click(screen.getByRole('button', { name: 'Skill anlegen' }));
    const form = await screen.findByRole('dialog', { name: 'Neuer Skill' });
    await user.type(within(form).getByRole('textbox', { name: 'Name' }), 'release-notes');
    await user.type(within(form).getByRole('textbox', { name: 'Beschreibung' }), 'Immer.');
    await user.type(within(form).getByRole('textbox', { name: 'Text' }), 'So.');
    await submit(user);
    expect(await within(form).findByText('Den Namen gibt es schon.')).toBeTruthy();
    expect(within(form).getByText('Etwas anderes.')).toBeTruthy();
  });

  it('tells a failed server in a toast and sends the form as it is by then', async () => {
    const user = userEvent.setup();
    renderSection({ 'POST /api/v1/skills': unavailable });
    await cardOf('release-notes');
    await user.click(screen.getByRole('button', { name: 'Skill anlegen' }));
    const form = await screen.findByRole('dialog', { name: 'Neuer Skill' });
    await user.type(within(form).getByRole('textbox', { name: 'Name' }), 'changelog');
    await user.type(within(form).getByRole('textbox', { name: 'Beschreibung' }), 'Immer.');
    await user.type(within(form).getByRole('textbox', { name: 'Text' }), 'So.');
    await submit(user);
    await waitFor(() => expect(toastNamed('Skill nicht gespeichert')).toBeDefined());
    await user.type(within(form).getByRole('textbox', { name: 'Text' }), ' Und so.');
    act(() => runToastAction(toastNamed('Skill nicht gespeichert')!.id));
    await waitFor(() => expect(calls('POST', '/api/v1/skills')).toHaveLength(2));
    expect(calls('POST', '/api/v1/skills')[1].body).toMatchObject({ body: 'So. Und so.' });
  });

  it('changes a skill from its valid text, with a fixed name, and switches it off', async () => {
    const user = userEvent.setup();
    renderSection();
    await user.click(within(await cardOf('release-notes')).getByRole('button', { name: '„release-notes“ bearbeiten' }));
    const form = await screen.findByRole('dialog', { name: 'Skill „release-notes“ bearbeiten' });
    const body = await within(form).findByRole('textbox', { name: 'Text' });
    expect((body as HTMLTextAreaElement).value).toBe('# release-notes\n\nSo geht es.');
    expect(within(form).getByRole('textbox', { name: 'Name' }).hasAttribute('readonly')).toBe(true);
    await user.clear(within(form).getByRole('textbox', { name: 'Beschreibung' }));
    await user.type(within(form).getByRole('textbox', { name: 'Beschreibung' }), 'Für jedes Release.');
    await user.click(within(form).getByRole('switch', { name: 'Aktiv (gilt ab dem nächsten Auftrag)' }));
    await user.click(within(form).getByRole('button', { name: 'Speichern' }));

    await waitFor(() => expect(calls('PATCH', '/api/v1/skills/sk_notes')).toHaveLength(1));
    expect(calls('PATCH', '/api/v1/skills/sk_notes')[0].body).toEqual({ description: 'Für jedes Release.', body: '# release-notes\n\nSo geht es.', active: false });
    expect(await within(await cardOf('release-notes')).findByText('Abgeschaltet')).toBeTruthy();
  });

  it('waits for the text before it saves, and says when it could not be read', async () => {
    const user = userEvent.setup();
    renderSection({ 'GET /api/v1/skills/sk_notes': unavailable });
    await user.click(within(await cardOf('release-notes')).getByRole('button', { name: '„release-notes“ bearbeiten' }));
    const form = await screen.findByRole('dialog', { name: 'Skill „release-notes“ bearbeiten' });
    expect(await within(form).findByText(/Der Text des Skills konnte nicht geladen werden/)).toBeTruthy();
    await submit(user);
    expect(calls('PATCH', '/api/v1/skills/sk_notes')).toHaveLength(0);
  });
});

describe('Skills: versions', () => {
  it('reads an old version and restores it as a new one', async () => {
    const user = userEvent.setup();
    renderSection();
    await user.click(within(await cardOf('release-notes')).getByRole('button', { name: 'Versionen von „release-notes“' }));
    const dialog = await screen.findByRole('dialog', { name: 'Versionen von „release-notes“' });
    expect(await within(dialog).findByText('Neuer Text.')).toBeTruthy();
    const restore = within(dialog).getByRole('button', { name: 'Diese Version wiederherstellen' });
    expect(restore.getAttribute('aria-disabled')).toBe('true');

    const old = within(dialog).getByRole('radio', { name: /^Version 1 von Bob/ });
    expect(within(dialog).getByText('freigegeben von Mara Lindqvist')).toBeTruthy();
    await user.click(old);
    expect(await within(dialog).findByText('Alter Text.')).toBeTruthy();
    expect(within(dialog).getByText('Alte Beschreibung.')).toBeTruthy();
    await user.click(within(dialog).getByRole('button', { name: 'Diese Version wiederherstellen' }));

    await waitFor(() => expect(calls('POST', '/api/v1/skills/sk_notes/versions/v_1/restore')).toHaveLength(1));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(toastNamed('Version 1 von „release-notes“ wiederhergestellt')).toBeDefined();
  });

  it('offers to try again when restoring fails', async () => {
    const user = userEvent.setup();
    let answer: 'fail' | 'ok' = 'fail';
    renderSection({ 'POST /api/v1/skills/sk_notes/versions/v_1/restore': () => (answer === 'fail' ? unavailable() : { body: { data: skill({ version: 3 }) } }) });
    await user.click(within(await cardOf('release-notes')).getByRole('button', { name: 'Versionen von „release-notes“' }));
    const dialog = await screen.findByRole('dialog', { name: 'Versionen von „release-notes“' });
    await user.click(await within(dialog).findByRole('radio', { name: /^Version 1 / }));
    await user.click(within(dialog).getByRole('button', { name: 'Diese Version wiederherstellen' }));
    await waitFor(() => expect(toastNamed('Version 1 nicht wiederhergestellt')).toBeDefined());
    answer = 'ok';
    act(() => runToastAction(toastNamed('Version 1 nicht wiederhergestellt')!.id));
    await waitFor(() => expect(toastNamed('Version 1 von „release-notes“ wiederhergestellt')).toBeDefined());
  });

  it('says when the versions or a text could not be loaded, and tries again', async () => {
    const user = userEvent.setup();
    let versions: 'fail' | 'ok' = 'fail';
    renderSection({
      'GET /api/v1/skills/sk_notes/versions': () => (versions === 'fail' ? unavailable() : { body: list([versionOf(2)]) }),
      'GET /api/v1/skills/sk_notes/versions/v_2': unavailable,
    });
    await user.click(within(await cardOf('release-notes')).getByRole('button', { name: 'Versionen von „release-notes“' }));
    const dialog = await screen.findByRole('dialog', { name: 'Versionen von „release-notes“' });
    expect(await within(dialog).findByText('Die Versionen konnten nicht geladen werden')).toBeTruthy();
    versions = 'ok';
    await user.click(within(dialog).getByRole('button', { name: 'Erneut versuchen' }));
    expect(await within(dialog).findByText('Der Text dieser Version konnte nicht geladen werden')).toBeTruthy();
    await user.click(within(dialog).getByRole('button', { name: 'Erneut versuchen' }));
    await waitFor(() => expect(calls('GET', '/api/v1/skills/sk_notes/versions/v_2')).toHaveLength(2));
  });
});

describe('Skills: proposals', () => {
  it('shows a proposal next to the valid version, with the agent, the item and the reason, and approves it', async () => {
    const user = userEvent.setup();
    renderSection();
    const dialog = await openProposal(user, 'release-notes');
    expect(await within(dialog).findByText('Vorgeschlagener Text.')).toBeTruthy();
    expect(within(dialog).getByText('# release-notes', { exact: false })).toBeTruthy();
    expect(within(dialog).getByRole('heading', { name: 'Gültig: Version 2' })).toBeTruthy();
    expect(within(dialog).getByText(/^Bob · /)).toBeTruthy();
    expect(within(dialog).getByText('Ich habe die Notizen zweimal von Hand gebaut.')).toBeTruthy();
    expect((await within(dialog).findByRole('link', { name: 'WEB-47 Release 2.4 vorbereiten' })).getAttribute('href')).toBe('/items/WEB-47');

    await user.click(within(dialog).getByRole('button', { name: 'Freigeben' }));
    await waitFor(() => expect(calls('POST', '/api/v1/skill-proposals/pr_notes/approve')).toHaveLength(1));
    expect(calls('POST', '/api/v1/skill-proposals/pr_notes/approve')[0].body).toEqual({});
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(toastNamed('Vorschlag für „release-notes“ freigegeben')).toBeDefined();
  });

  it('offers to try again when approving fails', async () => {
    const user = userEvent.setup();
    let answer: 'fail' | 'ok' = 'fail';
    renderSection({ 'POST /api/v1/skill-proposals/pr_notes/approve': () => (answer === 'fail' ? unavailable() : { body: { data: skill({ version: 3 }) } }) });
    const dialog = await openProposal(user, 'release-notes');
    await within(dialog).findByText('Vorgeschlagener Text.');
    await user.click(within(dialog).getByRole('button', { name: 'Freigeben' }));
    await waitFor(() => expect(toastNamed('Vorschlag nicht freigegeben')).toBeDefined());
    answer = 'ok';
    act(() => runToastAction(toastNamed('Vorschlag nicht freigegeben')!.id));
    await waitFor(() => expect(toastNamed('Vorschlag für „release-notes“ freigegeben')).toBeDefined());
  });

  it('offers no second try when the proposal was decided or replaced meanwhile', async () => {
    const user = userEvent.setup();
    renderSection({ 'POST /api/v1/skill-proposals/pr_notes/approve': () => problem(409, 'skill_proposal_closed', { detail: 'Der Vorschlag ist nicht mehr offen.' }) });
    const dialog = await openProposal(user, 'release-notes');
    await within(dialog).findByText('Vorgeschlagener Text.');
    await user.click(within(dialog).getByRole('button', { name: 'Freigeben' }));
    await waitFor(() => expect(toastNamed('Vorschlag nicht freigegeben')).toBeDefined());
    expect(toastNamed('Vorschlag nicht freigegeben')!.action).toBeUndefined();
  });

  it('takes a proposal over with changes: the form starts with it and saving approves it', async () => {
    const user = userEvent.setup();
    renderSection();
    const dialog = await openProposal(user, 'release-notes');
    await within(dialog).findByText('Vorgeschlagener Text.');
    await user.click(within(dialog).getByRole('button', { name: 'Mit Änderungen übernehmen' }));

    const form = await screen.findByRole('dialog', { name: '„release-notes“ mit Änderungen übernehmen' });
    expect((within(form).getByRole('textbox', { name: 'Text' }) as HTMLTextAreaElement).value).toBe('Vorgeschlagener Text.');
    expect(within(form).queryByRole('switch')).toBeNull();
    await user.type(within(form).getByRole('textbox', { name: 'Text' }), ' Mit Datum.');
    await user.click(within(form).getByRole('button', { name: 'Freigeben' }));

    await waitFor(() => expect(calls('POST', '/api/v1/skill-proposals/pr_notes/approve')).toHaveLength(1));
    expect(calls('POST', '/api/v1/skill-proposals/pr_notes/approve')[0].body).toEqual({ description: change.description, body: 'Vorgeschlagener Text. Mit Datum.' });
    expect(toastNamed('Vorschlag für „release-notes“ freigegeben')).toBeDefined();
  });

  it('shows a proposed new skill without a valid version, and takes it over under its name', async () => {
    const user = userEvent.setup();
    renderSection();
    const dialog = await openProposal(user, 'pr-checkliste');
    expect(await within(dialog).findByText('Checkliste für Pull Requests.')).toBeTruthy();
    expect(within(dialog).getByText(/Ein neuer Skill: freigegeben ist er aktiv/)).toBeTruthy();
    expect(within(dialog).queryByText('Aus Item')).toBeNull();
    await user.click(within(dialog).getByRole('button', { name: 'Mit Änderungen übernehmen' }));
    const form = await screen.findByRole('dialog', { name: '„pr-checkliste“ mit Änderungen übernehmen' });
    expect((within(form).getByRole('textbox', { name: 'Name' }) as HTMLInputElement).value).toBe('pr-checkliste');
    await submit(user);
    await waitFor(() => expect(calls('POST', '/api/v1/skill-proposals/pr_new/approve')).toHaveLength(1));
  });

  it('rejects a proposal with a reason, which it asks for first', async () => {
    const user = userEvent.setup();
    renderSection();
    const dialog = await openProposal(user, 'release-notes');
    await within(dialog).findByText('Vorgeschlagener Text.');
    await user.click(within(dialog).getByRole('button', { name: 'Ablehnen' }));
    const reason = within(dialog).getByRole('textbox', { name: 'Warum nicht' });
    expect(document.activeElement).toBe(reason);
    await user.click(within(dialog).getByRole('button', { name: 'Ablehnen' }));
    expect(within(dialog).getByText('Sag, warum du den Vorschlag ablehnst.')).toBeTruthy();

    await user.click(within(dialog).getByRole('button', { name: 'Zurück' }));
    expect(within(dialog).queryByRole('textbox', { name: 'Warum nicht' })).toBeNull();
    await user.click(within(dialog).getByRole('button', { name: 'Ablehnen' }));
    await user.type(within(dialog).getByRole('textbox', { name: 'Warum nicht' }), 'Das Changelog gehört nicht dazu.');
    await user.click(within(dialog).getByRole('button', { name: 'Ablehnen' }));

    await waitFor(() => expect(calls('POST', '/api/v1/skill-proposals/pr_notes/reject')).toHaveLength(1));
    expect(calls('POST', '/api/v1/skill-proposals/pr_notes/reject')[0].body).toEqual({ reason: 'Das Changelog gehört nicht dazu.' });
    expect(toastNamed('Vorschlag für „release-notes“ abgelehnt')).toBeDefined();
  });

  it('shows a refused reason at its field and a failed server in a toast', async () => {
    const user = userEvent.setup();
    let answer: 'invalid' | 'fail' = 'invalid';
    renderSection({ 'POST /api/v1/skill-proposals/pr_notes/reject': () => (answer === 'invalid' ? invalid({ reason: ['Der Grund ist zu lang.'] }) : unavailable()) });
    const dialog = await openProposal(user, 'release-notes');
    await within(dialog).findByText('Vorgeschlagener Text.');
    await user.click(within(dialog).getByRole('button', { name: 'Ablehnen' }));
    await user.type(within(dialog).getByRole('textbox', { name: 'Warum nicht' }), 'Zu lang.');
    await user.click(within(dialog).getByRole('button', { name: 'Ablehnen' }));
    expect(await within(dialog).findByText('Der Grund ist zu lang.')).toBeTruthy();

    answer = 'fail';
    await user.click(within(dialog).getByRole('button', { name: 'Ablehnen' }));
    await waitFor(() => expect(toastNamed('Vorschlag nicht abgelehnt')).toBeDefined());
    act(() => runToastAction(toastNamed('Vorschlag nicht abgelehnt')!.id));
    await waitFor(() => expect(calls('POST', '/api/v1/skill-proposals/pr_notes/reject')).toHaveLength(3));
  });

  it('says when a proposal could not be loaded, tries again, and names an item the person does not see', async () => {
    const user = userEvent.setup();
    let answer: 'fail' | 'ok' = 'fail';
    renderSection({
      'GET /api/v1/skill-proposals/pr_notes': () => (answer === 'fail' ? unavailable() : { body: { data: { ...change, body: 'Vorgeschlagener Text.' } } }),
      'GET /api/v1/references': () => ({ body: { data: { items: [], pages: [] } } }),
    });
    const dialog = await openProposal(user, 'release-notes');
    expect(await within(dialog).findByText('Der Vorschlag konnte nicht geladen werden')).toBeTruthy();
    expect(within(dialog).getByRole('button', { name: 'Freigeben' }).getAttribute('aria-disabled')).toBe('true');
    answer = 'ok';
    await user.click(within(dialog).getByRole('button', { name: 'Erneut versuchen' }));
    expect(await within(dialog).findByText('Vorgeschlagener Text.')).toBeTruthy();
    expect(await within(dialog).findByText('Ein Item, das du nicht siehst')).toBeTruthy();
  });
});
