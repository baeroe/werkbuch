import { QueryClient, QueryClientProvider, QueryObserver, type QueryKey } from '@tanstack/react-query';
import { act, renderHook } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { ApiError } from '@/api/client';
import type { LiveEvent } from '@/api/live';
import { resetToasts } from '@/components/ui/toast';
import { runWithUndo, undoLatest } from '@/lib/undo';
import { useLiveGone, usePageGone, useTemplateGone } from '@/lib/liveGone';
import { useUiStore } from '@/store/ui';
import { mockApi, type MockApi } from '@/test/api';
import { project, webTree } from '@/test/fixtures';
import { qk } from './keys';
import { LIVE_BURST_MS, LIVE_MAX_WAIT_MS, useLiveConnected, useLiveItem, useLiveSync } from './live';
import { usePageVersion, usePageVersions } from './pages';
import { useMembers, useProject, useProjects } from './projects';

/* The live connection stands in as a bus the test sends messages over. */
const bus = vi.hoisted(() => ({
  listeners: new Set<(event: LiveEvent) => void>(),
  connected: true,
  watched: [] as string[],
  released: [] as string[],
}));

const inertia = vi.hoisted(() => ({ reload: vi.fn() }));
vi.mock('@inertiajs/react', () => ({ router: { reload: inertia.reload } }));

vi.mock('@/api/live', () => ({
  subscribeLive: (callback: (event: LiveEvent) => void) => {
    bus.listeners.add(callback);
    return () => bus.listeners.delete(callback);
  },
  isLiveConnected: () => bus.connected,
  subscribeLiveStatus: () => () => {},
  watchItem: (id: string) => {
    bus.watched.push(id);
    return () => bus.released.push(id);
  },
}));

let queryClient: QueryClient;
let api: MockApi | null = null;
const stops: (() => void)[] = [];

function wrapper({ children }: { children: ReactNode }) {
  return <QueryClientProvider client={queryClient}>{children}</QueryClientProvider>;
}

function send(overrides: Partial<LiveEvent>): void {
  const event: LiveEvent = { event_id: 'ev_1', type: 'work_item.updated', project_id: 'p_web', page_id: null, template_id: null, item_id: 'wi_web_47', comment_id: null, actor_id: 'u_ida', ...overrides };
  act(() => bus.listeners.forEach((listener) => listener(event)));
}

/** A query a screen shows (an active observer), counting how often it is fetched; `hold` keeps the next fetch open. */
async function shown(queryKey: QueryKey) {
  let fetches = 0;
  let held: Promise<void> | null = null;
  const observer = new QueryObserver(queryClient, {
    queryKey,
    queryFn: async () => {
      fetches += 1;
      if (held) await held;
      return fetches;
    },
    staleTime: Infinity,
  });
  stops.push(observer.subscribe(() => {}));
  await act(() => vi.advanceTimersByTimeAsync(0));
  return {
    fetches: () => fetches,
    stale: () => queryClient.getQueryState(queryKey)?.isInvalidated,
    hold: () => {
      let release = () => {};
      held = new Promise<void>((resolve) => (release = resolve));
      return () => {
        held = null;
        release();
      };
    },
  };
}

async function pass(ms: number): Promise<void> {
  await act(() => vi.advanceTimersByTimeAsync(ms));
}

/** A mutation of the screen that runs until the returned function is called; its `onSettled` loads `reloads` again. */
function mutating(reloads: QueryKey | null) {
  let finish = () => {};
  const done = new Promise<void>((resolve) => (finish = resolve));
  const mutation = queryClient.getMutationCache().build(queryClient, {
    mutationFn: () => done,
    onSettled: () => (reloads ? queryClient.invalidateQueries({ queryKey: reloads }) : undefined),
  });
  const run = mutation.execute(undefined);
  return async () => {
    finish();
    await act(() => run);
    await pass(0);
  };
}

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
  queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  bus.listeners.clear();
  bus.watched = [];
  bus.released = [];
  bus.connected = true;
  useUiStore.setState({ flashIds: [] });
});

afterEach(() => {
  api?.restore();
  api = null;
  resetToasts();
  stops.splice(0).forEach((stop) => stop());
  queryClient.clear();
  vi.useRealTimers();
});

describe('useLiveConnected', () => {
  it('reads whether live updates arrive', () => {
    bus.connected = false;
    const { result } = renderHook(() => useLiveConnected());

    expect(result.current).toBe(false);
  });
});

describe('useLiveSync', () => {
  it('makes items and activity stale once for a burst of events, when the messages pause', async () => {
    const items = await shown(qk.workItems.list({ project: 'p_web' }));
    const activity = await shown(qk.activity.list({ item: 'wi_web_47', pages: 'all' }));
    const inbox = await shown(qk.notifications.list({}));
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: 'ev_1' });
    await pass(100);
    send({ event_id: 'ev_2', type: 'work_item.state_changed' });
    await pass(250);
    send({ event_id: 'ev_3', item_id: 'wi_web_42' });
    await pass(LIVE_BURST_MS - 1);
    expect(items.fetches()).toBe(1);

    await pass(1);

    expect(items.fetches()).toBe(2);
    expect(activity.fetches()).toBe(2);
    expect(inbox.fetches()).toBe(1);
  });

  it('loads at the latest after two seconds of a steady stream, and never restarts a fetch still on its way', async () => {
    const items = await shown(qk.workItems.list({}));
    renderHook(() => useLiveSync(), { wrapper });
    const release = items.hold();

    // a message every 100 ms for three seconds: the burst never pauses
    for (let n = 1; n <= 30; n += 1) {
      send({ event_id: `ev_${n}` });
      await pass(100);
      // the first load comes after two seconds, not later, and its slow answer is never cancelled for a new one
      expect(items.fetches()).toBe(n < LIVE_MAX_WAIT_MS / 100 ? 1 : 2);
    }
    await pass(LIVE_BURST_MS);
    expect(items.fetches()).toBe(2);
    expect(queryClient.getQueryState(qk.workItems.list({}))?.fetchStatus).toBe('fetching');

    // the answer may be older than the messages that came meanwhile: once more, and only once
    release();
    await pass(0);
    expect(items.fetches()).toBe(3);
    await pass(LIVE_MAX_WAIT_MS);
    expect(items.fetches()).toBe(3);
    expect(queryClient.getQueryState(qk.workItems.list({}))?.status).toBe('success');
  });

  it('drops an event it has seen', async () => {
    const items = await shown(qk.workItems.list({}));
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: 'ev_1' });
    await pass(LIVE_BURST_MS);
    send({ event_id: 'ev_1' });
    await pass(LIVE_BURST_MS);

    expect(items.fetches()).toBe(2);
  });

  it('never drops notifications.changed as a duplicate (no event behind it)', async () => {
    const inbox = await shown(qk.notifications.list({ unread_only: true }));
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: null, type: 'notifications.changed', project_id: null, item_id: null, actor_id: null });
    await pass(LIVE_BURST_MS);
    send({ event_id: null, type: 'notifications.changed', project_id: null, item_id: null, actor_id: null });
    await pass(LIVE_BURST_MS);

    expect(inbox.fetches()).toBe(3);
  });

  it('makes the inbox stale on notifications.changed, and nothing else', async () => {
    const inbox = await shown(qk.notifications.list({}));
    const items = await shown(qk.workItems.list({}));
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: null, type: 'notifications.changed', project_id: null, item_id: null, actor_id: null, unread_changed: true });
    await pass(LIVE_BURST_MS);

    expect(inbox.fetches()).toBe(2);
    expect(items.fetches()).toBe(1);
  });

  it('makes comments and activity stale on comment events', async () => {
    const comments = await shown(qk.comments.list({ item: 'wi_web_47', pages: 'all' }));
    const activity = await shown(qk.activity.list({ item: 'wi_web_47' }));
    const items = await shown(qk.workItems.list({}));
    renderHook(() => useLiveSync(), { wrapper });

    send({ type: 'comment.created', comment_id: 'c_1' });
    await pass(LIVE_BURST_MS);

    expect(comments.fetches()).toBe(2);
    expect(activity.fetches()).toBe(2);
    expect(items.fetches()).toBe(1);
  });

  it('makes the questions and the activity stale on question events (WEBU-247)', async () => {
    const questions = await shown(qk.questions.list({ item: 'wi_web_47', pages: 'all' }));
    const activity = await shown(qk.activity.list({ item: 'wi_web_47' }));
    const comments = await shown(qk.comments.list({ item: 'wi_web_47', pages: 'all' }));
    renderHook(() => useLiveSync(), { wrapper });

    send({ type: 'question.answered', item_id: 'wi_web_47' });
    await pass(LIVE_BURST_MS);

    expect(questions.fetches()).toBe(2);
    expect(activity.fetches()).toBe(2);
    expect(comments.fetches()).toBe(1);
  });

  it('makes „Zu tun“ stale on questions, items and the end of a run, never on a comment (WEBU-249)', async () => {
    const todo = await shown(qk.todo.list({}));
    renderHook(() => useLiveSync(), { wrapper });

    for (const [n, type] of ['question.asked', 'work_item.updated', 'work_item.state_changed', 'agent_run.finished'].entries()) {
      send({ event_id: `ev_${n}`, type, item_id: 'wi_web_47' });
      await pass(LIVE_BURST_MS);
    }
    send({ event_id: 'ev_comment', type: 'comment.created', item_id: 'wi_web_47' });
    await pass(LIVE_BURST_MS);

    expect(todo.fetches()).toBe(5);
  });

  it('loads the projects again on project events and a new org role, so the channels follow (K14)', async () => {
    const projects = await shown(qk.projects.list({ include_archived: true }));
    const members = await shown(qk.members.list({ project: 'p_web' }));
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: 'ev_1', type: 'project.member_added', item_id: null });
    await pass(LIVE_BURST_MS);
    send({ event_id: 'ev_2', type: 'user.role_changed', project_id: null, item_id: null });
    await pass(LIVE_BURST_MS);

    expect(projects.fetches()).toBe(3);
    expect(members.fetches()).toBe(2);
  });

  it('loads the lists of items again on project.updated: their keys name the identifier (T14-M6)', async () => {
    const items = await shown(qk.workItems.list({ project: 'p_web' }));
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: 'ev_1', type: 'project.updated', item_id: null });
    await pass(LIVE_BURST_MS);

    expect(items.fetches()).toBe(2);
  });

  it('reloads the items after the ranks of a project were redistributed (A448)', async () => {
    const items = await shown(qk.workItems.list({ project: 'p_web' }));
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: 'ev_1', type: 'project.ranks_redistributed', item_id: null });
    await pass(LIVE_BURST_MS);

    expect(items.fetches()).toBe(2);
  });

  it('loads the agent settings of a project again when they change or a member comes or goes (WEBU-32)', async () => {
    const agents = await shown(qk.projectAgents.detail('p_web'));
    const repository = await shown(qk.repository.detail('p_web'));
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: 'ev_1', type: 'project.agent_settings_updated', item_id: null });
    await pass(LIVE_BURST_MS);
    expect([agents.fetches(), repository.fetches()]).toEqual([2, 1]);

    send({ event_id: 'ev_2', type: 'project.member_added', item_id: null });
    await pass(LIVE_BURST_MS);
    expect([agents.fetches(), repository.fetches()]).toEqual([3, 1]);
  });

  it('loads the repo of a project and the GitHub page again when the repo or its guard changes, the runners on a run (WEBU-27)', async () => {
    const repository = await shown(qk.repository.detail('p_web'));
    const github = await shown(qk.github.detail('status'));
    const runners = await shown(qk.runners.list({ pages: 'all' }));
    const runs = await shown(qk.runs.list({ active: true }));
    renderHook(() => useLiveSync(), { wrapper });
    const counts = () => [repository, github, runners, runs].map((query) => query.fetches());

    send({ event_id: 'ev_1', type: 'project.merge_guard_detected', item_id: null });
    await pass(LIVE_BURST_MS);
    expect(counts()).toEqual([2, 2, 1, 1]);

    send({ event_id: 'ev_2', type: 'project.repository_changed', item_id: null });
    send({ event_id: 'ev_3', type: 'project.merge_guard_confirmed', item_id: null });
    await pass(LIVE_BURST_MS);
    expect(counts()).toEqual([3, 3, 1, 1]);

    send({ event_id: 'ev_4', type: 'agent_run.started', item_id: 'wi_47' });
    await pass(LIVE_BURST_MS);
    expect(counts()).toEqual([3, 3, 2, 2]);
  });

  it('reads only the details of items when checks changed, no list, and lights no row up (A648)', async () => {
    const detail = await shown(qk.workItems.detail('WEB-47'));
    const list = await shown(qk.workItems.list({ project: 'p_web' }));
    const activity = await shown(qk.activity.list({ item: 'wi_47' }));
    renderHook(() => useLiveSync(), { wrapper });
    send({ event_id: null, type: 'work_item.checks_changed', item_id: 'wi_47' });
    await pass(LIVE_BURST_MS);
    expect([detail.fetches(), list.fetches(), activity.fetches()]).toEqual([2, 1, 1]);
    // the next one, without an event too, is no repeat; a line of a log lights nothing up either
    send({ event_id: null, type: 'work_item.checks_changed', item_id: 'wi_47' });
    send({ event_id: null, type: 'agent_run.log', item_id: 'wi_47', run_id: 'run_1' });
    await pass(LIVE_BURST_MS);
    expect([detail.fetches(), list.fetches(), activity.fetches()]).toEqual([3, 1, 1]);
    expect(useUiStore.getState().flashIds).toEqual([]);
  });

  it('reads the detail of an item again when a run there is queued, starts, ends or is canceled (WEBU-28)', async () => {
    const byKey = await shown(qk.workItems.detail('WEB-47'));
    const byId = await shown(qk.workItems.detail('wi_47'));
    const list = await shown(qk.workItems.list({ project: 'p_web' }));
    renderHook(() => useLiveSync(), { wrapper });
    const counts = () => [byKey, byId, list].map((query) => query.fetches());

    send({ event_id: 'ev_1', type: 'agent_run.queued', item_id: 'wi_47' });
    await pass(LIVE_BURST_MS);
    expect(counts()).toEqual([2, 2, 1]);

    send({ event_id: 'ev_2', type: 'agent_run.started', item_id: 'wi_47' });
    await pass(LIVE_BURST_MS);
    expect(counts()).toEqual([3, 3, 1]);

    send({ event_id: 'ev_3', type: 'agent_run.finished', item_id: 'wi_47' });
    send({ event_id: 'ev_4', type: 'agent_run.canceled', item_id: 'wi_47' });
    await pass(LIVE_BURST_MS);
    expect(counts()).toEqual([4, 4, 1]);

    // a run without an item (a review of a PR without one) names no detail; another event of a run names none either
    send({ event_id: 'ev_5', type: 'agent_run.finished', item_id: null });
    send({ event_id: 'ev_6', type: 'agent_run.lease_lost', item_id: 'wi_47' });
    await pass(LIVE_BURST_MS);
    expect(counts()).toEqual([4, 4, 1]);
  });

  it('reads the item again when the guard of its project changes, and only the grown log on agent_run.log (WEBU-28)', async () => {
    const item = await shown(qk.workItems.detail('WEB-47'));
    const log = await shown(qk.runs.log('run_1'));
    const other = await shown(qk.runs.log('run_2'));
    const runs = await shown(qk.runs.list({ item: 'wi_47' }));
    renderHook(() => useLiveSync(), { wrapper });
    const counts = () => [item, log, other, runs].map((query) => query.fetches());

    send({ event_id: 'ev_1', type: 'project.merge_guard_detected', item_id: null });
    await pass(LIVE_BURST_MS);
    expect(counts()).toEqual([2, 1, 1, 1]);

    send({ event_id: null, type: 'agent_run.log', item_id: 'wi_47', run_id: 'run_1' });
    await pass(LIVE_BURST_MS);
    expect(counts()).toEqual([2, 2, 1, 1]);

    // a log message without its run names nothing to read
    send({ event_id: null, type: 'agent_run.log', item_id: 'wi_47' });
    await pass(LIVE_BURST_MS);
    expect(counts()).toEqual([2, 2, 1, 1]);
  });

  it('loads the account and its rights of the page again on a new org role, nothing else of the page (M2)', async () => {
    inertia.reload.mockClear();
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: 'ev_1', type: 'user.role_changed', project_id: null, item_id: null });
    send({ event_id: 'ev_2', type: 'user.role_changed', project_id: null, item_id: null });
    expect(inertia.reload).not.toHaveBeenCalled();
    await pass(LIVE_BURST_MS);

    // once for the burst
    expect(inertia.reload).toHaveBeenCalledTimes(1);
    expect(inertia.reload).toHaveBeenCalledWith({ only: ['auth'] });
  });

  it('loads everything a screen shows again once the connection is back', async () => {
    const shownKeys = [qk.workItems.all, qk.activity.all, qk.comments.all, qk.projects.all, qk.members.all, qk.notifications.all, qk.pages.all, qk.pageVersions.all];
    const queries = [];
    for (const key of shownKeys) queries.push(await shown([...key, 'list']));
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: null, type: 'live.reconnected', project_id: null, item_id: null, actor_id: null });
    await pass(LIVE_BURST_MS);

    expect(queries.map((query) => query.fetches())).toEqual([2, 2, 2, 2, 2, 2, 2, 2]);
    expect(useUiStore.getState().flashIds).toEqual([]);
  });

  it('loads what the person lost access to, so the screen shows it as not found (A281)', async () => {
    let lost = false;
    const ops = project('OPS', 'member');
    api = mockApi({
      'GET /api/v1/projects': () => ({ body: { data: lost ? [] : [ops], links: {}, meta: { next_cursor: null, total: lost ? 0 : 1 } } }),
      'GET /api/v1/projects/OPS': () => (lost ? { status: 404, body: { reason: 'not_found' } } : { body: { data: ops } }),
      'GET /api/v1/projects/p_ops/members': () =>
        lost ? { status: 404, body: { reason: 'not_found' } } : { body: { data: [], links: {}, meta: { next_cursor: null, total: 0 } } },
    });
    const { result } = renderHook(
      () => {
        useLiveSync();
        return { projects: useProjects({ include_archived: true }), project: useProject('OPS'), members: useMembers('p_ops') };
      },
      { wrapper },
    );
    await vi.waitFor(() => expect(result.current.project.data).toEqual(ops));

    lost = true;
    send({ event_id: null, type: 'live.refused', project_id: 'p_ops', item_id: null, actor_id: null });
    await pass(LIVE_BURST_MS);
    await vi.waitFor(() => expect(result.current.project.error).not.toBeNull());

    expect(result.current.projects.data?.items).toEqual([]);
    expect((result.current.project.error as ApiError | null)?.status).toBe(404);
    expect((result.current.members.error as ApiError | null)?.status).toBe(404);
  });

  it('loads items, history, comments and the inbox again when a channel is refused', async () => {
    const queries = [];
    for (const key of [qk.workItems.detail('OPS-12'), qk.activity.list({ item: 'wi_ops_12' }), qk.comments.list({ item: 'wi_ops_12' }), qk.notifications.list({})]) {
      queries.push(await shown(key));
    }
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: null, type: 'live.refused', project_id: null, item_id: 'wi_ops_12', actor_id: null });
    await pass(LIVE_BURST_MS);

    expect(queries.map((query) => query.fetches())).toEqual([2, 2, 2, 2]);
    // a refusal is no change: the item does not light up
    expect(useUiStore.getState().flashIds).toEqual([]);
  });

  describe('a channel Reverb holds now (live.subscribed): what loaded before it may have missed a message', () => {
    const held = (project_id: string | null, item_id: string | null) => ({ event_id: null, type: 'live.subscribed', project_id, item_id, actor_id: null });

    it('loads the inbox, the projects and the items again once the own channel is held', async () => {
      const inbox = await shown(qk.notifications.list({}));
      const projects = await shown(qk.projects.list({ include_archived: true }));
      const items = await shown(qk.workItems.detail('WEB-47'));
      const comments = await shown(qk.comments.list({ item: 'wi_web_47', pages: 'all' }));
      renderHook(() => useLiveSync(), { wrapper });

      send(held(null, null));
      await pass(LIVE_BURST_MS);

      expect([inbox.fetches(), projects.fetches(), items.fetches(), comments.fetches()]).toEqual([2, 2, 2, 1]);
      // the person's own channel names no item: nothing lights up
      expect(useUiStore.getState().flashIds).toEqual([]);
    });

    it('loads the inbox again after its answer when it was on its way as the channel was held', async () => {
      const inbox = await shown(qk.notifications.list({}));
      const release = inbox.hold();
      void queryClient.refetchQueries({ queryKey: qk.notifications.all });
      await pass(0);
      renderHook(() => useLiveSync(), { wrapper });

      send(held(null, null));
      await pass(LIVE_BURST_MS);
      expect(inbox.fetches()).toBe(2);
      release();
      await pass(0);

      expect(inbox.fetches()).toBe(3);
    });

    it('loads what a project channel carries, not the inbox and no comments', async () => {
      const queries = [];
      for (const key of [
        qk.workItems.list({ project: 'p_web' }),
        qk.activity.list({ item: 'wi_web_47' }),
        qk.projects.list({}),
        qk.members.list({ project: 'p_web' }),
        qk.pages.list({ project: 'p_web' }),
        qk.pageVersions.list({ page: 'pg_web_structure' }),
        qk.notifications.list({}),
        qk.comments.list({ item: 'wi_web_47' }),
      ]) {
        queries.push(await shown(key));
      }
      renderHook(() => useLiveSync(), { wrapper });

      send(held('p_web', null));
      await pass(LIVE_BURST_MS);

      expect(queries.map((query) => query.fetches())).toEqual([2, 2, 2, 2, 2, 2, 1, 1]);
    });

    it('loads only the comments and the history of the item whose channel is held, and lights nothing up', async () => {
      const queries = [];
      for (const key of [
        qk.comments.list({ item: 'wi_web_47', pages: 'all' }),
        qk.activity.list({ item: 'wi_web_47', pages: 'all' }),
        qk.comments.list({ item: 'wi_web_30', pages: 'all' }),
        qk.activity.list({ item: 'wi_web_30', pages: 'all' }),
        qk.workItems.list({ project: 'p_web' }),
        qk.notifications.list({}),
      ]) {
        queries.push(await shown(key));
      }
      renderHook(() => useLiveSync(), { wrapper });

      send(held(null, 'wi_web_47'));
      await pass(LIVE_BURST_MS);

      expect(queries.map((query) => query.fetches())).toEqual([2, 2, 1, 1, 1, 1]);
      expect(useUiStore.getState().flashIds).toEqual([]);
    });

    it('loads each query once for many channels held together (a page load with many projects)', async () => {
      const items = await shown(qk.workItems.list({}));
      const inbox = await shown(qk.notifications.list({}));
      renderHook(() => useLiveSync(), { wrapper });

      send(held(null, null));
      for (let index = 0; index < 40; index += 1) send(held(`p_${index}`, null));
      await pass(LIVE_BURST_MS);

      expect([items.fetches(), inbox.fetches()]).toEqual([2, 2]);
    });
  });

  it('loads nothing again for a refused channel of a project it knows is deleted, whichever message comes first', async () => {
    for (const order of [['project.deleted', 'live.refused'], ['live.refused', 'project.deleted']]) {
      const projects = await shown(qk.projects.list({ include_archived: true }));
      const project = await shown(qk.projects.detail('WEB'));
      queryClient.setQueryData(qk.projects.detail('WEB'), { id: 'p_web', identifier: 'WEB' });
      const items = await shown(qk.workItems.list({ preset: 'view' }));
      const inbox = await shown(qk.notifications.list({}));
      const { unmount } = renderHook(() => useLiveSync(), { wrapper });

      for (const type of order) send({ event_id: type === 'live.refused' ? null : 'ev_del', type, project_id: 'p_web', item_id: null, actor_id: null });
      await pass(LIVE_BURST_MS);

      // deleted wins: the lists that name the project load, the project's own queries and everything else stay
      expect([projects.fetches(), project.fetches(), items.fetches(), inbox.fetches()], order.join(' then ')).toEqual([2, 1, 1, 1]);

      send({ event_id: null, type: 'live.refused', project_id: 'p_web', item_id: null, actor_id: null });
      await pass(LIVE_BURST_MS);
      expect([projects.fetches(), project.fetches(), items.fetches(), inbox.fetches()]).toEqual([2, 1, 1, 1]);
      unmount();
      stops.splice(0).forEach((stop) => stop());
      queryClient.clear();
    }
  });

  it('tells the screens what was deleted and forgets it when it stops (F36)', async () => {
    const { result, unmount } = renderHook(() => {
      useLiveSync();
      return useLiveGone('wi_app_3', 'p_app');
    }, { wrapper });
    expect(result.current).toBe(false);

    send({ event_id: 'ev_1', type: 'work_item.deleted', project_id: 'p_app', item_id: 'wi_app_3' });
    expect(result.current).toBe(true);
    unmount();

    const again = renderHook(() => useLiveGone('wi_app_3'));
    expect(again.result.current).toBe(false);
  });

  it('remembers the last 200 deleted things, not every one', async () => {
    const first = await shown(qk.workItems.detail('WEB-1'));
    queryClient.setQueryData(qk.workItems.detail('WEB-1'), { item: { id: 'wi_0' } });
    const second = await shown(qk.workItems.detail('WEB-2'));
    queryClient.setQueryData(qk.workItems.detail('WEB-2'), { item: { id: 'wi_1' } });
    renderHook(() => useLiveSync(), { wrapper });

    for (let n = 0; n < 200; n += 1) send({ event_id: `ev_del_${n}`, type: 'work_item.deleted', item_id: `wi_${n}` });
    await pass(LIVE_BURST_MS);
    expect([first.fetches(), second.fetches()]).toEqual([1, 1]);

    send({ event_id: 'ev_del_200', type: 'work_item.deleted', item_id: 'wi_200' });
    await pass(LIVE_BURST_MS);
    // the oldest fell out: its query loads again (it would say the item is gone), the next one stays alone
    expect([first.fetches(), second.fetches()]).toEqual([2, 1]);
  });

  it('passes over messages no screen shows', async () => {
    const items = await shown(qk.workItems.list({}));
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: 'ev_9', type: 'bot.created', project_id: null, item_id: null });
    await pass(LIVE_BURST_MS);

    expect(items.stale()).toBe(false);
    expect(items.fetches()).toBe(1);
  });

  it('does not load what was deleted (it would answer 404), only what lists it', async () => {
    const projects = await shown(qk.projects.list({ include_archived: true }));
    const project = await shown(qk.projects.detail('WEB'));
    queryClient.setQueryData(qk.projects.detail('WEB'), { id: 'p_web', identifier: 'WEB' });
    const members = await shown(qk.members.list({ project: 'p_web' }));
    const list = await shown(qk.workItems.list({ filter: { conditions: [{ field: 'project', op: 'is', value: 'p_web' }] } }));
    const mine = await shown(qk.workItems.list({ preset: 'view' }));
    const detail = await shown(qk.workItems.detail('APP-3'));
    queryClient.setQueryData(qk.workItems.detail('APP-3'), { item: { id: 'wi_app_3' } });
    const activity = await shown(qk.activity.list({ item: 'wi_app_3', pages: 'all' }));
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: 'ev_1', type: 'work_item.deleted', project_id: 'p_app', item_id: 'wi_app_3' });
    send({ event_id: 'ev_2', type: 'project.deleted', project_id: 'p_web', item_id: null });
    await pass(LIVE_BURST_MS);

    expect([projects, mine].map((query) => query.fetches())).toEqual([2, 2]);
    expect([project, members, list, detail, activity].map((query) => query.fetches())).toEqual([1, 1, 1, 1, 1]);
    // not even stale: another view of them mounting would fetch them and get 404 (left alone until the screen is left)
    expect([project, members, list, detail, activity].some((query) => query.stale())).toBe(false);
  });

  it('does not load a wiki page of a deleted project again when the connection comes back (N4)', async () => {
    const page = await shown(qk.pages.detail('pg_web_domain'));
    queryClient.setQueryData(qk.pages.detail('pg_web_domain'), { id: 'pg_web_domain', project_id: 'p_web' });
    const item = await shown(qk.workItems.detail('WEB-1'));
    queryClient.setQueryData(qk.workItems.detail('WEB-1'), { item: { id: 'wi_web_1', project_id: 'p_web' } });
    const inbox = await shown(qk.notifications.list({}));
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: 'ev_1', type: 'project.deleted', project_id: 'p_web', item_id: null });
    await pass(LIVE_BURST_MS);
    send({ event_id: null, type: 'live.reconnected', project_id: null, item_id: null });
    await pass(LIVE_BURST_MS);

    // their answers name the project: they would answer 404
    expect([page.fetches(), item.fetches(), inbox.fetches()]).toEqual([1, 1, 2]);
  });

  it('asks for no version of a page whose project was deleted, also when the connection comes back', async () => {
    const version = { id: 'pv_domain_1', page_id: 'pg_web_domain', version: 1, title: 'Domain-Umzug', author_id: 'u_mara', created_at: '2026-10-20T08:00:00Z' };
    api = mockApi({
      'GET /api/v1/pages/pg_web_domain/versions': () => ({ body: { data: [version], links: {}, meta: { next_cursor: null, total: 1 } } }),
      'GET /api/v1/pages/pg_web_domain/versions/pv_domain_1': () => ({ body: { data: { ...version, content: null, content_json: null } } }),
    });
    const asked = () => api!.calls.filter((call) => call.url.startsWith('/api/v1/pages/pg_web_domain/versions')).map((call) => call.url);
    const { result } = renderHook(
      () => ({ list: usePageVersions('pg_web_domain', 'p_web'), text: usePageVersion('pg_web_domain', 'pv_domain_1', 'p_web') }),
      { wrapper },
    );
    renderHook(() => useLiveSync(), { wrapper });
    await vi.waitFor(() => expect(result.current.list.isSuccess && result.current.text.isSuccess).toBe(true));
    expect(asked()).toHaveLength(2);

    send({ event_id: 'ev_1', type: 'project.deleted', project_id: 'p_web', item_id: null });
    await pass(LIVE_BURST_MS);
    send({ event_id: null, type: 'live.reconnected', project_id: null, item_id: null });
    await pass(LIVE_BURST_MS);
    await pass(0);

    // their keys and answers name the page, not its project: only the project tells they would answer 404 now
    expect(asked()).toHaveLength(2);
  });

  it('does not load again a fetch it waited for when its project went meanwhile', async () => {
    const members = await shown(qk.members.list({ project: 'p_web' }));
    renderHook(() => useLiveSync(), { wrapper });
    const release = members.hold();
    void queryClient.refetchQueries({ queryKey: qk.members.all });
    await pass(0);

    send({ event_id: 'ev_1', type: 'project.member_added', item_id: null });
    await pass(LIVE_BURST_MS);
    send({ event_id: 'ev_2', type: 'project.deleted', item_id: null });
    await pass(LIVE_BURST_MS);
    release();
    await pass(0);

    expect(members.fetches()).toBe(2);
  });

  it('marks only stale while a mutation runs, and the mutation’s own refetch wins', async () => {
    const items = await shown(qk.workItems.list({}));
    renderHook(() => useLiveSync(), { wrapper });
    const settle = mutating(qk.workItems.all);

    send({ event_id: 'ev_1' });
    await pass(LIVE_BURST_MS);
    // the optimistic state stays on screen: nothing is fetched under it
    expect(items.fetches()).toBe(1);
    expect(items.stale()).toBe(true);

    await settle();

    // the mutation loaded the items itself; the live event adds no second fetch
    expect(items.fetches()).toBe(2);
    expect(items.stale()).toBe(false);
  });

  it('refetches what arrived during a mutation once it settles (K12)', async () => {
    const inbox = await shown(qk.notifications.list({}));
    renderHook(() => useLiveSync(), { wrapper });
    const settle = mutating(qk.workItems.all);
    const second = mutating(null);

    send({ event_id: null, type: 'notifications.changed', project_id: null, item_id: null, actor_id: null });
    await pass(LIVE_BURST_MS);
    expect(inbox.fetches()).toBe(1);

    await settle();
    // another mutation still runs
    expect(inbox.fetches()).toBe(1);

    await second();
    expect(inbox.fetches()).toBe(2);
  });

  it('fetches again after the mutation what was being fetched when the event came', async () => {
    const items = await shown(qk.workItems.list({}));
    renderHook(() => useLiveSync(), { wrapper });
    const settle = mutating(null);
    const release = items.hold();
    void queryClient.refetchQueries({ queryKey: qk.workItems.all });
    await pass(0);

    send({ event_id: 'ev_1' });
    await pass(LIVE_BURST_MS);
    release();
    await pass(0);
    // the answer that was on its way may be older than the event
    expect(items.fetches()).toBe(2);
    expect(items.stale()).toBe(false);

    await settle();

    expect(items.fetches()).toBe(3);
  });

  it('keeps an item hidden while its removal can still be undone, and loads once the removal ran', async () => {
    const items = await shown(qk.workItems.list({}));
    renderHook(() => useLiveSync(), { wrapper });
    let finish = () => {};
    const removal = vi.fn(() => queryClient.getMutationCache().build(queryClient, { mutationFn: () => new Promise<void>((resolve) => (finish = resolve)) }).execute(undefined));
    runWithUndo({ label: 'WEB-47 gelöscht', run: removal });

    send({ event_id: 'ev_1' });
    await pass(LIVE_BURST_MS);
    // the list would bring the hidden row back while the toast still offers undo
    expect(items.fetches()).toBe(1);
    expect(items.stale()).toBe(true);

    await pass(5_000 - LIVE_BURST_MS);
    expect(removal).toHaveBeenCalledTimes(1);
    expect(items.fetches()).toBe(1);

    finish();
    await pass(0);
    expect(items.fetches()).toBe(2);
  });

  it('keeps a reload it waited for out of the undo window when the screen cancels it and hides an item (T7-I1)', async () => {
    const items = await shown(qk.workItems.list({}));
    renderHook(() => useLiveSync(), { wrapper });
    const release = items.hold();
    void queryClient.refetchQueries({ queryKey: qk.workItems.all });
    await pass(0);
    send({ event_id: 'ev_1' });
    await pass(LIVE_BURST_MS);
    expect(items.fetches()).toBe(2);

    // as `hideAtOnce` does: cancel the reload on its way, take the item out of the list, then offer undo
    let finish = () => {};
    const removal = vi.fn(() => queryClient.getMutationCache().build(queryClient, { mutationFn: () => new Promise<void>((resolve) => (finish = resolve)) }).execute(undefined));
    act(() => {
      void queryClient.cancelQueries({ queryKey: qk.workItems.all });
      queryClient.setQueryData(qk.workItems.list({}), 0);
      runWithUndo({ label: 'WEB-47 archiviert', run: removal });
    });
    release();
    await pass(0);
    // a reload now would answer the item as the server still has it and put it back
    expect(items.fetches()).toBe(2);

    await pass(5_000);
    expect(removal).toHaveBeenCalledTimes(1);
    expect(items.fetches()).toBe(2);

    finish();
    await pass(0);
    expect(items.fetches()).toBe(3);
  });

  it('loads what came during the undo window once the change is taken back', async () => {
    const items = await shown(qk.workItems.list({}));
    renderHook(() => useLiveSync(), { wrapper });
    const undo = vi.fn();
    const run = vi.fn();
    runWithUndo({ label: 'WEB-47 archiviert', run, undo });

    send({ event_id: 'ev_1' });
    await pass(LIVE_BURST_MS);
    expect(items.fetches()).toBe(1);

    act(() => void undoLatest());
    await pass(0);

    expect(undo).toHaveBeenCalledTimes(1);
    expect(run).not.toHaveBeenCalled();
    expect(items.fetches()).toBe(2);
  });

  it('waits for a fetch still on its way when the mutation settles, then loads once', async () => {
    const items = await shown(qk.workItems.list({}));
    renderHook(() => useLiveSync(), { wrapper });
    const settle = mutating(null);
    const release = items.hold();
    void queryClient.refetchQueries({ queryKey: qk.workItems.all });
    await pass(0);

    send({ event_id: 'ev_1' });
    await pass(LIVE_BURST_MS);
    await settle();
    // the answer on its way is not cancelled for a new one
    expect(items.fetches()).toBe(2);

    release();
    await pass(0);
    expect(items.fetches()).toBe(3);
  });

  it('forgets a fetch it waited for when its query left the cache', async () => {
    const items = await shown(qk.workItems.list({}));
    renderHook(() => useLiveSync(), { wrapper });
    const settle = mutating(null);
    items.hold();
    void queryClient.refetchQueries({ queryKey: qk.workItems.all });
    await pass(0);

    send({ event_id: 'ev_1' });
    await pass(LIVE_BURST_MS);
    stops.splice(0).forEach((stop) => stop());
    queryClient.removeQueries({ queryKey: qk.workItems.all });
    await settle();

    expect(items.fetches()).toBe(2);
    expect(queryClient.getQueryCache().findAll({ queryKey: qk.workItems.all })).toEqual([]);
  });

  it('flashes the changed item', async () => {
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: 'ev_1', item_id: 'wi_web_47' });
    send({ event_id: 'ev_2', type: 'project.updated', item_id: null });

    // with the new data, not before
    expect(useUiStore.getState().flashIds).toEqual([]);
    await pass(LIVE_BURST_MS);
    expect(useUiStore.getState().flashIds).toEqual(['wi_web_47']);
  });

  describe('wiki pages', () => {
    /** Holds every request of the fake API until the returned function is called. */
    function holdRequests(): () => void {
      let release = () => {};
      const held = new Promise<void>((resolve) => (release = resolve));
      const answer = globalThis.fetch;
      globalThis.fetch = async (...args) => {
        await held;
        return answer(...args);
      };
      return () => {
        globalThis.fetch = answer;
        release();
      };
    }

    /** A query a screen shows whose answer is always `data`, counting how often it is fetched. */
    async function showing(queryKey: QueryKey, data: unknown) {
      let fetches = 0;
      const observer = new QueryObserver(queryClient, {
        queryKey,
        queryFn: () => {
          fetches += 1;
          return Promise.resolve(data);
        },
        staleTime: Infinity,
      });
      stops.push(observer.subscribe(() => {}));
      await act(() => vi.advanceTimersByTimeAsync(0));
      return { fetches: () => fetches, stale: () => queryClient.getQueryState(queryKey)?.isInvalidated };
    }

    it('refreshes the pages on a page event and leaves a deleted page alone', async () => {
      const tree = await shown(qk.pages.list({ project: 'p_web' }));
      const structure = await showing(qk.pages.detail('pg_web_structure'), { id: 'pg_web_structure', project_id: 'p_web' });
      const tech = await showing(qk.pages.detail('pg_web_tech'), { id: 'pg_web_tech', project_id: 'p_web' });
      const versions = await shown(qk.pageVersions.list({ page: 'pg_web_domain' }));
      const version = await showing(qk.pageVersions.detail('pv_domain_1'), { id: 'pv_domain_1', page_id: 'pg_web_domain' });
      const structureRef = await shown(qk.references.page('pg_web_structure'));
      const techRef = await shown(qk.references.page('pg_web_tech'));
      const items = await shown(qk.workItems.list({}));
      const { result } = renderHook(
        () => {
          useLiveSync();
          return { page: usePageGone('pg_web_domain'), other: useLiveGone('pg_web_domain') };
        },
        { wrapper },
      );

      send({ event_id: 'ev_1', type: 'page.created', page_id: 'pg_web_new', item_id: null });
      await pass(LIVE_BURST_MS);
      // a new page changes no title a reference shows
      expect([tree, structure, tech, versions, version, structureRef, techRef, items].map((query) => query.fetches())).toEqual([2, 2, 2, 2, 2, 1, 1, 1]);

      for (const [index, type] of ['page.updated', 'page.moved'].entries()) {
        send({ event_id: `ev_${index + 2}`, type, page_id: 'pg_web_structure', item_id: null });
        await pass(LIVE_BURST_MS);
      }
      // a new title or place shows in the references to the page as well (K15)
      expect([tree, structure, tech, versions, version, structureRef, techRef, items].map((query) => query.fetches())).toEqual([4, 4, 4, 4, 4, 3, 3, 1]);

      send({ event_id: 'ev_4', type: 'page.deleted', page_id: 'pg_web_tech', page_ids: ['pg_web_tech', 'pg_web_domain'], item_id: null });
      expect(result.current).toEqual({ page: true, other: false });
      await pass(LIVE_BURST_MS);

      // the tree, the pages that stay and every reference load (a reference asks no page itself: the deleted one goes
      // missing from the answer, no 404, and the reference stops showing its title, T18-M5); the deleted pages and
      // their versions stay as they are
      expect([tree, structure, structureRef, techRef].map((query) => query.fetches())).toEqual([5, 5, 4, 4]);
      expect([tech, versions, version].map((query) => query.fetches())).toEqual([4, 4, 4]);
      expect([tech, versions, version].some((query) => query.stale())).toBe(false);
      expect(items.fetches()).toBe(1);
      expect(useUiStore.getState().flashIds).toEqual([]);
    });

    it('loads the tree first when a message cannot name the deleted pages, and leaves alone what is no longer in it', async () => {
      api = mockApi({ 'GET /api/v1/projects/p_web/pages': () => ({ body: { data: webTree.filter((node) => node.id !== 'pg_web_tech'), meta: { total: 7 } } }) });
      const release = holdRequests();
      // the screen asks for the tree by the identifier: what it held tells the pages of the project
      const tree = await showing(qk.pages.list({ project: 'WEB' }), { items: webTree, next_cursor: null, total: 12 });
      const hosting = await showing(qk.pages.detail('pg_web_hosting'), { id: 'pg_web_hosting', project_id: 'p_web' });
      const domain = await shown(qk.pageVersions.list({ page: 'pg_web_domain' }));
      const lonely = await showing(qk.pages.detail('pg_web_lonely'), { id: 'pg_web_lonely', project_id: 'p_web' });
      const structure = await showing(qk.pages.detail('pg_web_structure'), { id: 'pg_web_structure', project_id: 'p_web' });
      const app = await showing(qk.pages.detail('pg_app_vision'), { id: 'pg_app_vision', project_id: 'p_app' });
      const items = await shown(qk.workItems.list({}));
      const { result } = renderHook(
        () => {
          useLiveSync();
          return [usePageGone('pg_web_tech'), usePageGone('pg_web_hosting'), usePageGone('pg_web_lonely'), usePageGone('pg_web_structure')];
        },
        { wrapper },
      );

      send({ event_id: 'ev_1', type: 'page.deleted', page_id: 'pg_web_tech', page_ids: null, item_id: null });
      send({ event_id: 'ev_2', type: 'work_item.updated', item_id: 'wi_web_47' });
      await pass(LIVE_BURST_MS);
      // the root is known at once; the rest waits for the tree, what else the burst carries does not
      expect(result.current).toEqual([true, false, false, false]);
      expect(items.fetches()).toBe(2);
      expect([tree, hosting, domain, lonely, structure, app].map((query) => query.fetches())).toEqual([1, 1, 1, 1, 1, 1]);

      // a page event while the tree is asked for waits as well
      send({ event_id: 'ev_3', type: 'page.updated', page_id: 'pg_web_structure', item_id: null });
      await pass(LIVE_BURST_MS);
      expect([tree, hosting, structure].map((query) => query.fetches())).toEqual([1, 1, 1]);

      release();
      await vi.waitFor(() => expect(tree.fetches()).toBe(2));
      expect(api.calls.map((call) => call.url)).toEqual(['/api/v1/projects/p_web/pages']);
      // a page of the project the tree holds no more is deleted (also one only its detail knew); the others load
      expect(result.current).toEqual([true, true, true, false]);
      expect([hosting, domain, lonely].map((query) => query.fetches())).toEqual([1, 1, 1]);
      expect([structure, app].map((query) => query.fetches())).toEqual([2, 2]);
    });

    it('takes no page as deleted that came into the cache while the tree was read', async () => {
      api = mockApi({ 'GET /api/v1/projects/p_web/pages': () => ({ body: { data: webTree.filter((node) => node.id !== 'pg_web_tech'), meta: { total: 7 } } }) });
      const release = holdRequests();
      const hosting = await showing(qk.pages.detail('pg_web_hosting'), { id: 'pg_web_hosting', project_id: 'p_web' });
      const { result } = renderHook(
        () => {
          useLiveSync();
          return [usePageGone('pg_web_hosting'), usePageGone('pg_web_fresh')];
        },
        { wrapper },
      );

      send({ event_id: 'ev_1', type: 'page.deleted', page_id: 'pg_web_tech', page_ids: null, item_id: null });
      await pass(LIVE_BURST_MS);
      // created while the tree is read: the tree is older than the page
      const fresh = await showing(qk.pages.detail('pg_web_fresh'), { id: 'pg_web_fresh', project_id: 'p_web' });
      release();
      await vi.waitFor(() => expect(result.current).toEqual([true, false]));
      await pass(0);

      expect([hosting.fetches(), fresh.fetches()]).toEqual([1, 2]);
    });

    it('takes nothing as deleted when the tree cannot be read', async () => {
      api = mockApi({ 'GET /api/v1/projects/p_web/pages': () => ({ status: 500, body: { reason: 'server_error' } }) });
      const hosting = await showing(qk.pages.detail('pg_web_hosting'), { id: 'pg_web_hosting', project_id: 'p_web' });
      const { result } = renderHook(
        () => {
          useLiveSync();
          return usePageGone('pg_web_hosting');
        },
        { wrapper },
      );

      send({ event_id: 'ev_1', type: 'page.deleted', page_id: 'pg_web_tech', page_ids: null, item_id: null });
      await pass(LIVE_BURST_MS);
      await vi.waitFor(() => expect(hosting.fetches()).toBe(2));

      expect(result.current).toBe(false);
    });

    it('drops the check of the tree when the shell went meanwhile', async () => {
      api = mockApi({ 'GET /api/v1/projects/p_web/pages': () => ({ body: { data: [], meta: { total: 0 } } }) });
      const release = holdRequests();
      const hosting = await showing(qk.pages.detail('pg_web_hosting'), { id: 'pg_web_hosting', project_id: 'p_web' });
      const { unmount } = renderHook(() => useLiveSync(), { wrapper });

      send({ event_id: 'ev_1', type: 'page.deleted', page_id: 'pg_web_tech', page_ids: null, item_id: null });
      await pass(LIVE_BURST_MS);
      unmount();
      release();
      await vi.waitFor(() => expect(api!.calls).toHaveLength(1));
      await pass(0);

      expect(hosting.fetches()).toBe(1);
      const after = renderHook(() => usePageGone('pg_web_hosting'));
      expect(after.result.current).toBe(false);
    });

    it('remembers deleted pages apart from deleted projects and items: a large subtree pushes none of them out', async () => {
      const item = await showing(qk.workItems.detail('APP-3'), { item: { id: 'wi_app_3' } });
      const first = await showing(qk.pages.detail('pg_0'), { id: 'pg_0' });
      const { result } = renderHook(
        () => {
          useLiveSync();
          return [useLiveGone('wi_app_3'), usePageGone('pg_0'), usePageGone('pg_200')];
        },
        { wrapper },
      );

      send({ event_id: 'ev_1', type: 'work_item.deleted', project_id: 'p_app', item_id: 'wi_app_3' });
      const ids = Array.from({ length: 200 }, (_, index) => `pg_${index}`);
      send({ event_id: 'ev_2', type: 'page.deleted', page_id: 'pg_0', page_ids: ids, item_id: null });
      await pass(LIVE_BURST_MS);
      expect(result.current).toEqual([true, true, false]);
      expect([item.fetches(), first.fetches()]).toEqual([1, 1]);

      send({ event_id: 'ev_3', type: 'page.deleted', page_id: 'pg_200', page_ids: ['pg_200'], item_id: null });
      send({ event_id: 'ev_4', type: 'work_item.updated', project_id: 'p_app', item_id: 'wi_app_4' });
      await pass(LIVE_BURST_MS);
      // the oldest page fell out, the item stays deleted
      expect(result.current).toEqual([true, false, true]);
      expect([item.fetches(), first.fetches()]).toEqual([1, 2]);
    });
  });

  it('stops listening when the shell goes', async () => {
    const items = await shown(qk.workItems.list({}));
    const { unmount } = renderHook(() => useLiveSync(), { wrapper });
    send({ event_id: 'ev_1' });
    unmount();
    await pass(LIVE_BURST_MS);

    expect(bus.listeners.size).toBe(0);
    expect(items.fetches()).toBe(1);
  });
});

describe('templates and automations', () => {
  it('refreshes the templates and their runs on a template event, the automations on an automation event, and both on an item a run made', async () => {
    const templates = await shown(qk.templates.list({ project: 'p_app' }));
    const runs = await shown(qk.templateRuns.list({ template: 'tpl_app_report' }));
    const automations = await shown(qk.automations.list());
    const preview = await shown(qk.schedulePreview.list({ title: 'x' }));
    renderHook(() => useLiveSync(), { wrapper });
    const counts = () => [templates, runs, automations, preview].map((query) => query.fetches());

    // a failed run is a template event: the log shows it (T14-I1)
    send({ event_id: 'ev_1', type: 'template.run_failed', template_id: 'tpl_app_report', item_id: null });
    await pass(LIVE_BURST_MS);
    expect(counts()).toEqual([2, 2, 1, 1]);

    send({ event_id: 'ev_2', type: 'automation.updated', item_id: null });
    await pass(LIVE_BURST_MS);
    expect(counts()).toEqual([2, 2, 2, 1]);

    // an item made by hand leaves the templates alone
    send({ event_id: 'ev_3', type: 'work_item.created' });
    await pass(LIVE_BURST_MS);
    expect(counts()).toEqual([2, 2, 2, 1]);

    // a scheduled run ends in a new item: the log, the count and the next run of its template change with it
    send({ event_id: 'ev_4', type: 'work_item.created', template_id: 'tpl_app_report' });
    await pass(LIVE_BURST_MS);
    expect(counts()).toEqual([3, 3, 2, 1]);

    send({ event_id: 'ev_5', type: 'work_item.updated' });
    await pass(LIVE_BURST_MS);
    expect(counts()).toEqual([3, 3, 2, 1]);
  });

  it('never asks again for the runs of a template deleted elsewhere, and loads the items of its project (T14-I2, M3)', async () => {
    const templates = await shown(qk.templates.list({ project: 'p_app' }));
    const gone = await shown(qk.templateRuns.list({ template: 'tpl_app_report' }));
    const other = await shown(qk.templateRuns.list({ template: 'tpl_app_other' }));
    const items = await shown(qk.workItems.list({ project: 'p_app' }));
    const { result } = renderHook(() => ({ gone: useTemplateGone('tpl_app_report'), other: useTemplateGone('tpl_app_other') }), { wrapper });
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: 'ev_1', type: 'template.deleted', project_id: 'p_app', template_id: 'tpl_app_report', item_id: null });
    await pass(LIVE_BURST_MS);

    expect([templates, gone, other, items].map((query) => query.fetches())).toEqual([2, 1, 2, 2]);
    expect(gone.stale()).toBe(false);
    expect(result.current).toEqual({ gone: true, other: false });

    send({ event_id: null, type: 'live.reconnected', project_id: null, item_id: null });
    await pass(LIVE_BURST_MS);
    expect(gone.fetches()).toBe(1);
  });

  it('loads them again once the channel that carries them is held, and after the connection was gone', async () => {
    const templates = await shown(qk.templates.list({ project: 'p_app' }));
    const runs = await shown(qk.templateRuns.list({ template: 'tpl_app_report' }));
    const automations = await shown(qk.automations.list());
    renderHook(() => useLiveSync(), { wrapper });

    // the templates come on the channel of their project, the automations of the organisation on the own one (WEBU-73)
    send({ event_id: null, type: 'live.subscribed', project_id: 'p_app', item_id: null });
    await pass(LIVE_BURST_MS);
    expect([templates, runs, automations].map((query) => query.fetches())).toEqual([2, 2, 1]);

    send({ event_id: null, type: 'live.subscribed', project_id: null, item_id: null });
    await pass(LIVE_BURST_MS);
    expect([templates, runs, automations].map((query) => query.fetches())).toEqual([2, 2, 2]);

    send({ event_id: null, type: 'live.reconnected', project_id: null, item_id: null });
    await pass(LIVE_BURST_MS);
    expect([templates, runs, automations].map((query) => query.fetches())).toEqual([3, 3, 3]);
  });
});

describe('useLiveItem', () => {
  it('holds the channel of the item while it is shown, and none without an item', () => {
    const { rerender, unmount } = renderHook(({ id }: { id: string | null }) => useLiveItem(id), { initialProps: { id: 'wi_web_47' as string | null } });

    expect(bus.watched).toEqual(['wi_web_47']);
    rerender({ id: 'wi_web_30' });
    expect(bus.released).toEqual(['wi_web_47']);
    rerender({ id: null });
    unmount();

    expect(bus.watched).toEqual(['wi_web_47', 'wi_web_30']);
    expect(bus.released).toEqual(['wi_web_47', 'wi_web_30']);
  });
});

describe('the reference of an item', () => {
  it('loads again after work_item.updated and work_item.deleted of its item, not of another (14b2-M1a)', async () => {
    const own = await shown(qk.references.item('wi_web_30'));
    const other = await shown(qk.references.item('wi_web_47'));
    renderHook(() => useLiveSync(), { wrapper });

    // a renamed epic: the closed parent chip and the references in texts show its new title
    send({ event_id: 'ev_1', type: 'work_item.updated', item_id: 'wi_web_30' });
    await pass(LIVE_BURST_MS);
    expect(own.fetches()).toBe(2);
    expect(other.fetches()).toBe(1);

    // a deleted one: `GET /references` leaves it out without a 404, the reference reads it as gone
    send({ event_id: 'ev_2', type: 'work_item.deleted', item_id: 'wi_web_30' });
    await pass(LIVE_BURST_MS);
    expect(own.fetches()).toBe(3);
    expect(other.fetches()).toBe(1);
  });
});

describe('the wiki pages of an item', () => {
  const key = qk.pages.item('wi_web_47');

  it('loads again after page.updated, page.moved and page.deleted, also when the answer names the deleted page', async () => {
    const pages = await shown(key);
    queryClient.setQueryData(key, { items: [{ id: 'pg_web_tech', project_id: 'p_web' }], next_cursor: null, total: 1 });
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: 'ev_1', type: 'page.updated', page_id: 'pg_web_tech', item_id: null });
    await pass(LIVE_BURST_MS);
    expect(pages.fetches()).toBe(2);

    send({ event_id: 'ev_2', type: 'page.deleted', page_id: 'pg_web_tech', page_ids: ['pg_web_tech'], item_id: null });
    await pass(LIVE_BURST_MS);

    // the server leaves a deleted page out without a 404: the list reads it again instead of keeping the page
    expect(pages.fetches()).toBe(3);
  });

  it('asks nothing for an item that was deleted', async () => {
    const pages = await shown(key);
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: 'ev_1', type: 'work_item.deleted', item_id: 'wi_web_47' });
    await pass(LIVE_BURST_MS);
    send({ event_id: 'ev_2', type: 'page.updated', page_id: 'pg_web_tech', item_id: null });
    await pass(LIVE_BURST_MS);

    expect(pages.fetches()).toBe(1);
  });

  it('loads again after page.deleted that cannot name its pages, once the tree has been read', async () => {
    api = mockApi({ 'GET /api/v1/projects/p_web/pages': () => ({ body: { data: webTree, meta: { total: 12 } } }) });
    const pages = await shown(key);
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: 'ev_1', type: 'page.deleted', page_id: 'pg_web_tech', page_ids: null, item_id: null });
    await pass(LIVE_BURST_MS);
    await vi.waitFor(() => expect(pages.fetches()).toBe(2));
  });

  it('loads again when a project is deleted: a page of it may have named the item', async () => {
    const pages = await shown(key);
    renderHook(() => useLiveSync(), { wrapper });

    send({ event_id: 'ev_1', type: 'project.deleted', project_id: 'p_ops', item_id: null });
    await pass(LIVE_BURST_MS);

    expect(pages.fetches()).toBe(2);
  });
});
