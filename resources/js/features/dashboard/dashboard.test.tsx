/*
 * The dashboard (WEBU-249) against a fake REST API: „Zu tun“ with a question answered in place (the entry leaves, the
 * focus goes to the heading) and an item given back with its reason, the agents per bot, the manager's round and its
 * day, both empty, a failed „Zu tun“ and the reload of the agents on live messages.
 */

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { LiveEvent } from '@/api/live';
import { resetToasts } from '@/components/ui/toast';
import { mockApi, type MockApi, type MockRoute } from '@/test/api';
import { ida, lene, list, makeQuestion, mara, organization } from '@/test/fixtures';
import type { AgentActivity, AgentRun, TodoEntry } from '@/types';
import { DashboardScreen } from './DashboardScreen';

const inertia = vi.hoisted(() => ({ reload: vi.fn() }));
vi.mock('@inertiajs/react', async (original) => ({
  ...(await original<typeof import('@inertiajs/react')>()),
  usePage: () => ({ props: { auth: { user: lene, permissions: [] }, organization }, url: '/' }),
  router: { visit: vi.fn(), replace: vi.fn(), reload: inertia.reload, on: () => () => {} },
}));

const live = vi.hoisted(() => ({ listeners: new Set<(event: LiveEvent) => void>() }));
vi.mock('@/api/live', () => ({
  subscribeLive: (callback: (event: LiveEvent) => void) => {
    live.listeners.add(callback);
    return () => live.listeners.delete(callback);
  },
}));

const emit = (type: string) =>
  live.listeners.forEach((listener) => listener({ type, event_id: null, project_id: 'p_web', item_id: null, page_id: null, template_id: null, comment_id: null, actor_id: null } as LiveEvent));

let api: MockApi | undefined;

beforeEach(() => inertia.reload.mockClear());

afterEach(() => {
  api?.restore();
  api = undefined;
  resetToasts();
  vi.useRealTimers();
});

const question = makeQuestion();
const asked: TodoEntry = { kind: 'question', item: { id: 'wi_web_48', key: 'WEB-48', title: 'Newsletter' }, project: { id: 'p_web', identifier: 'WEB', name: 'Website' }, question, reason: null, reason_json: null, since: question.created_at };
const returned: TodoEntry = {
  kind: 'returned',
  item: { id: 'wi_web_12', key: 'WEB-12', title: 'Checkout' },
  project: { id: 'p_web', identifier: 'WEB', name: 'Website' },
  question: null,
  reason: 'Die CI ist zweimal rot geblieben. Bitte schau dir `checkout` an.',
  // the comment as stored: the dashboard renders it, Markdown never shows as text
  reason_json: {
    type: 'doc',
    content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Die CI ist zweimal rot geblieben. Bitte schau dir ' }, { type: 'text', text: 'checkout', marks: [{ type: 'code' }] }, { type: 'text', text: ' an.' }] }],
  },
  since: '2026-10-28T08:00:00Z',
};
const silent: TodoEntry = { ...returned, item: { id: 'wi_web_13', key: 'WEB-13', title: 'Ohne Grund' }, reason: null, reason_json: null };

const run = { id: 'run_1', type: 'work', causes: [{ kind: 'assigned' }], status: 'running', runner_name: 'mac-studio', started_at: '2026-10-28T08:48:00Z', finished_at: null } as AgentRun;
const kira: AgentActivity = {
  bot: { id: 'u_kira', name: 'Kira' },
  running: [
    { run, item: { id: 'wi_web_42', key: 'WEB-42', title: 'Startseite' } },
    { run: { ...run, id: 'run_2', runner_name: null }, item: null },
  ],
  waiting: 2,
  strands: [
    { item: { id: 'wi_web_52', key: 'WEB-52', title: 'Wartung' }, pr_number: 54, waits: 'ci' },
    { item: { id: 'wi_web_53', key: 'WEB-53', title: 'Impressum' }, pr_number: 55, waits: 'merge' },
    { item: { id: 'wi_web_54', key: 'WEB-54', title: 'Sitemap' }, pr_number: null, waits: 'answer' },
  ],
  manager: null,
};
const quiet: AgentActivity = { bot: { id: 'u_otto', name: 'Otto' }, running: [], waiting: 0, strands: [{ item: { id: 'wi_ops_1', key: 'OPS-1', title: 'Backup' }, pr_number: 9, waits: 'ci' }], manager: null };

function renderWith(agents: AgentActivity[], routes: Record<string, MockRoute>) {
  api = mockApi({ 'GET /api/v1/users': () => ({ body: list([mara, ida, lene]) }), ...routes });
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <DashboardScreen agents={agents} />
    </QueryClientProvider>,
  );
}

describe('DashboardScreen', () => {
  it('answers a question in place: the entry leaves and the focus goes to the heading', async () => {
    const user = userEvent.setup();
    let entries = [asked, returned, silent];
    renderWith([], {
      'GET /api/v1/todo': () => ({ body: { data: entries } }),
      'POST /api/v1/questions/q_1/answer': () => {
        entries = [returned, silent];
        return { body: { data: { ...question, state: 'answered', option_id: 'yes' } } };
      },
    });

    const block = screen.getByRole('region', { name: /^Zu tun/ });
    expect(await within(block).findByRole('heading', { name: 'Zu tun · 3' })).toBeTruthy();
    expect(document.title).toContain('Dashboard');
    expect(within(block).getByRole('link', { name: 'WEB-48 Newsletter' }).getAttribute('href')).toBe('/items/WEB-48');
    // the reason renders as rich text: `checkout` is code, no backtick shows
    const code = await within(block).findByText('checkout');
    expect(code.tagName).toBe('CODE');
    expect(block.textContent).not.toContain('`');
    expect(within(block).getAllByText('an dich zurückgegeben')).toHaveLength(2);

    await user.click(within(block).getByRole('button', { name: 'Ja' }));

    const heading = await within(block).findByRole('heading', { name: 'Zu tun · 2' });
    await waitFor(() => expect(document.activeElement).toBe(heading));
    expect(within(block).queryByRole('link', { name: 'WEB-48 Newsletter' })).toBeNull();
  });

  it('says when nothing waits and no agent works', async () => {
    renderWith([], { 'GET /api/v1/todo': () => ({ body: { data: [] } }) });

    expect(await screen.findByText('Nichts wartet auf dich')).toBeTruthy();
    expect(screen.getByText('Gerade arbeitet kein Agent')).toBeTruthy();
    expect(screen.getByRole('heading', { name: 'Zu tun · 0' })).toBeTruthy();
  });

  it('offers to try again when „Zu tun“ could not load', async () => {
    const user = userEvent.setup();
    let fails = true;
    renderWith([], { 'GET /api/v1/todo': () => (fails ? { status: 500, body: { title: 'Kaputt' } } : { body: { data: [returned] } }) });

    const retry = await screen.findByRole('button', { name: 'Erneut versuchen' });
    fails = false;
    await user.click(retry);
    expect(await screen.findByRole('heading', { name: 'Zu tun · 1' })).toBeTruthy();
  });

  it('shows per bot what runs, how many wait and the pull requests that wait for the CI or the merge', async () => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-10-28T09:00:00Z') });
    renderWith([kira, quiet], { 'GET /api/v1/todo': () => ({ body: { data: [] } }) });

    const block = screen.getByRole('region', { name: 'Agenten' });
    expect(within(block).getByText('Kira')).toBeTruthy();
    expect(within(block).getByRole('link', { name: 'WEB-42 Startseite' })).toBeTruthy();
    expect(within(block).getAllByText('Arbeit · zugewiesen · 12 Min. · mac-studio')).toHaveLength(1);
    expect(within(block).getByText('Ohne Item')).toBeTruthy();
    expect(within(block).getByText('Arbeit · zugewiesen · 12 Min. · —')).toBeTruthy();
    expect(within(block).getByText('wartet auf die CI von #54')).toBeTruthy();
    expect(within(block).getByText('wartet auf den Merge von #55')).toBeTruthy();
    expect(within(block).getByText('wartet auf eine Antwort')).toBeTruthy();
    expect(within(block).getByText('2 Aufträge in der Warteschlange')).toBeTruthy();
    expect(within(block).getByText('Otto')).toBeTruthy();
    expect(within(block).getAllByText(/Warteschlange/)).toHaveLength(1);
  });

  it('shows the manager its round or the next one and what rounds did today, with links to the items', () => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-10-28T09:00:00Z') });
    const day = { nudges: 2, nudged: [{ id: 'wi_web_42', key: 'WEB-42', title: 'Startseite' }], created: [{ id: 'wi_web_60', key: 'WEB-60', title: 'Login wirft 500' }], assigned: [] };
    const klaus: AgentActivity = { bot: { id: 'u_klaus', name: 'Klaus' }, running: [], waiting: 0, strands: [], manager: { round: null, next_at: '2026-10-28T09:15:00Z', ...day } };
    const { rerender } = renderWith([klaus], { 'GET /api/v1/todo': () => ({ body: { data: [] } }) });

    const block = screen.getByRole('region', { name: 'Agenten' });
    expect(within(block).getByText(/^nächste Runde heute \d\d:15$/)).toBeTruthy();
    const line = within(block).getByText(/^heute:/);
    expect(line.textContent).toBe('heute: 2 angestoßen (WEB-42), 1 Bug (WEB-60), 0 Tickets verteilt');
    const bug = within(line).getByRole('link', { name: 'WEB-60' });
    expect(bug.getAttribute('href')).toBe('/items/WEB-60');
    expect(bug.getAttribute('title')).toBe('Login wirft 500');

    const round = { ...run, id: 'run_round', type: 'manage', causes: [], started_at: '2026-10-28T08:57:00Z' } as AgentRun;
    const client = new QueryClient();
    const again = (manager: AgentActivity['manager']) =>
      rerender(
        <QueryClientProvider client={client}>
          <DashboardScreen agents={[{ ...klaus, manager }]} />
        </QueryClientProvider>,
      );
    again({ ...klaus.manager!, round, next_at: null });
    expect(within(block).getByText('Runde läuft · 3 Min. · mac-studio')).toBeTruthy();
    again({ ...klaus.manager!, round: { ...round, status: 'queued', runner_name: null, started_at: null }, next_at: null });
    expect(within(block).getByText('Runde wartet auf einen Runner')).toBeTruthy();
    // neither a round nor a next one: only the day stands
    again({ ...klaus.manager!, next_at: null });
    expect(within(block).queryByText(/Runde/)).toBeNull();
    expect(within(block).getByText(/^heute:/)).toBeTruthy();
  });

  it('reloads the agents once per burst of runs, items and answers, never for a log line or a comment', async () => {
    renderWith([], { 'GET /api/v1/todo': () => ({ body: { data: [] } }) });
    vi.useFakeTimers();

    act(() => {
      emit('agent_run.log');
      emit('comment.created');
    });
    act(() => vi.advanceTimersByTime(1000));
    expect(inertia.reload).not.toHaveBeenCalled();

    act(() => {
      emit('agent_run.started');
      emit('work_item.updated');
      emit('live.reconnected');
    });
    act(() => vi.advanceTimersByTime(1000));
    expect(inertia.reload).toHaveBeenCalledTimes(1);
    expect(inertia.reload).toHaveBeenCalledWith({ only: ['agents'] });

    // an answer opens the strand that waited for it, before any run starts
    act(() => emit('question.answered'));
    act(() => vi.advanceTimersByTime(1000));
    expect(inertia.reload).toHaveBeenCalledTimes(2);
  });
});
