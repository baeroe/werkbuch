/*
 * The dashboard, the start page (WEBU-249, spec `2026-12-18-zu-tun-und-klaus-design.md` 7.2): „Zu tun“ beside what the
 * agents do. „Zu tun“ loads `GET /todo` (`useTodo`, the query of the sidebar's count too); a question is answered right
 * here with the card of the item (`QuestionCard`; after the answer the focus goes to the heading of the block), a returned item says the agent's reason and links the item. The
 * block „Agenten“ is the page's prop `agents` (ListAgentActivity): per bot its runs on a runner (item, step, duration,
 * runner), how many wait, and the strands that wait for an answer, or whose PR waits for the CI or the merge. For the
 * manager (WEBU-261) its round or the next one, and a line of what rounds did today with links to the items.
 *
 * Live: `useLiveSync` makes „Zu tun“ stale on `question.*`, `work_item.*` and the end of a run; the agents reload as a
 * partial visit on `agent_run.*`, `work_item.*` and `question.*` (a burst once, after it paused for `LIVE_BURST_MS`).
 */

import { Link, router } from '@inertiajs/react';
import { Bot, CircleDot, Hourglass, ListChecks, ListTodo, MessageCircleQuestion, PauseCircle, Timer, Undo2 } from 'lucide-react';
import { Fragment, useEffect, useRef } from 'react';
import { subscribeLive } from '@/api/live';
import { useToday } from '@/components/fields/itemData';
import { EmptyState } from '@/components/ui/EmptyState';
import { ErrorState } from '@/components/ui/ErrorState';
import { Skeleton, SkeletonGroup } from '@/components/ui/Skeleton';
import { RichTextView } from '@/editor/RichTextView';
import { formatWhen } from '@/features/item-detail/activity/when';
import { formatDuration, isBusy, runDuration, runLabel } from '@/features/item-detail/agents/runParts';
import { QuestionCard } from '@/features/questions/QuestionCard';
import { useNow } from '@/features/settings/org/runners/runnerParts';
import { LIVE_BURST_MS } from '@/hooks/live';
import { useOrganization } from '@/hooks/organization';
import { useTodo } from '@/hooks/questions';
import { t, tn } from '@/lib/i18n';
import { paths } from '@/lib/links';
import { useDocumentTitle } from '@/lib/useDocumentTitle';
import type { AgentActivity, AgentManagerActivity, TodoEntry } from '@/types';

/** The key and title of an item as a link to its page. */
function ItemLink({ item }: { item: { key: string; title: string } }) {
  return (
    <Link href={paths.item(item.key)} className="min-w-0 truncate font-medium text-accent-text underline-offset-2 hover:underline">
      <span className="tabular-nums" translate="no">
        {item.key}
      </span>{' '}
      {item.title}
    </Link>
  );
}

function TodoRow({ entry, onSettled }: { entry: TodoEntry; onSettled: () => void }) {
  if (entry.question) {
    return (
      <li className="flex flex-col gap-2">
        <span className="flex min-w-0 items-center gap-2">
          <MessageCircleQuestion className="size-4 shrink-0 text-accent-text" aria-hidden="true" />
          <ItemLink item={entry.item} />
        </span>
        <QuestionCard question={entry.question} onSettled={onSettled} />
      </li>
    );
  }
  return (
    <li className="flex flex-col gap-1">
      <span className="flex min-w-0 items-center gap-2">
        <Undo2 className="size-4 shrink-0 text-muted" aria-hidden="true" />
        <ItemLink item={entry.item} />
        <span className="shrink-0 text-sm text-muted">{t('dashboard.todo.returned')}</span>
      </span>
      {entry.reason_json && <RichTextView value={entry.reason_json} preset="comment" className="line-clamp-3 pl-6 text-sm text-muted" />}
    </li>
  );
}

function TodoBlock() {
  const todo = useTodo();
  // an answered question leaves the list: the focus goes to the heading, which says how many are left
  const heading = useRef<HTMLHeadingElement>(null);
  const titleId = 'dashboard-todo';
  let content;
  if (todo.isPending) {
    content = (
      <SkeletonGroup>
        <Skeleton className="h-24" />
        <Skeleton className="h-6" />
      </SkeletonGroup>
    );
  } else if (todo.isError) {
    content = <ErrorState description={todo.error.message || t('errors.no_answer')} onRetry={() => void todo.refetch()} retrying={todo.isFetching} />;
  } else if (todo.data.length === 0) {
    content = <EmptyState icon={ListTodo} title={t('dashboard.todo.empty.title')} description={t('dashboard.todo.empty.description')} />;
  } else {
    content = (
      <ul className="flex flex-col gap-5">
        {todo.data.map((entry) => (
          <TodoRow key={entry.question?.id ?? entry.item.id} entry={entry} onSettled={() => heading.current?.focus()} />
        ))}
      </ul>
    );
  }
  return (
    <section aria-labelledby={titleId} className="flex min-w-0 flex-col gap-3 rounded-card border border-line bg-surface p-4 shadow-elev-1">
      <h2 ref={heading} id={titleId} tabIndex={-1} className="font-display text-base font-bold tracking-title text-ink outline-none">
        {todo.data ? t('dashboard.todo.title_count', { count: todo.data.length }) : t('dashboard.todo.title')}
      </h2>
      {content}
    </section>
  );
}

/** What a strand without a run waits for: the wording of the item's head for an answer (`AgentNotice`). */
const WAITS = { answer: 'dashboard.agents.waits_answer', ci: 'dashboard.agents.waits_ci', merge: 'dashboard.agents.waits_merge' } as const;

/** The round of the manager or the next one, and what rounds did today: each count with links to its items. */
function ManagerRows({ manager, now }: { manager: AgentManagerActivity; now: number }) {
  const { today } = useToday();
  const timeZone = useOrganization().data.timezone;
  const { round } = manager;
  let when;
  if (round && isBusy(round)) when = t('dashboard.agents.manager.round_running', { duration: formatDuration(runDuration(round, now) ?? 0), runner: round.runner_name ?? '—' });
  else if (round) when = t('dashboard.agents.manager.round_waiting');
  else if (manager.next_at) when = t('dashboard.agents.manager.next', { when: formatWhen(manager.next_at, today, timeZone) });
  const parts = [
    { text: tn('dashboard.agents.manager.nudged', manager.nudges), items: manager.nudged },
    { text: tn('dashboard.agents.manager.created', manager.created.length), items: manager.created },
    { text: tn('dashboard.agents.manager.assigned', manager.assigned.length), items: manager.assigned },
  ];
  return (
    <>
      {when && (
        <li className="flex items-center gap-2 text-sm text-muted">
          <Timer className="size-3.5 shrink-0" aria-hidden="true" />
          {when}
        </li>
      )}
      <li className="flex min-w-0 items-start gap-2 text-sm text-muted">
        <ListChecks className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
        <span className="min-w-0">
          {t('dashboard.agents.manager.today')}{' '}
          {parts.map((part, index) => (
            <Fragment key={index}>
              {index > 0 && ', '}
              {part.text}
              {part.items.length > 0 && ' ('}
              {part.items.map((item, at) => (
                <Fragment key={item.id}>
                  {at > 0 && ', '}
                  <Link href={paths.item(item.key)} title={item.title} className="text-accent-text tabular-nums underline-offset-2 hover:underline" translate="no">
                    {item.key}
                  </Link>
                </Fragment>
              ))}
              {part.items.length > 0 && ')'}
            </Fragment>
          ))}
        </span>
      </li>
    </>
  );
}

function BotRows({ activity, now }: { activity: AgentActivity; now: number }) {
  return (
    <li className="flex flex-col gap-1.5">
      <span className="flex items-center gap-2 font-medium text-ink">
        <Bot className="size-4 text-muted" aria-hidden="true" />
        {activity.bot.name}
      </span>
      <ul className="flex flex-col gap-1 pl-6">
        {activity.running.map(({ run, item }) => (
          <li key={run.id} className="flex min-w-0 flex-wrap items-center gap-x-2">
            <CircleDot className="size-3.5 shrink-0 text-accent-text" aria-hidden="true" />
            {item ? <ItemLink item={item} /> : <span className="text-muted">{t('dashboard.agents.no_item')}</span>}
            <span className="text-sm text-muted">
              {t('dashboard.agents.running', { step: runLabel(run), duration: formatDuration(runDuration(run, now) ?? 0), runner: run.runner_name ?? '—' })}
            </span>
          </li>
        ))}
        {activity.strands.map((strand) => (
          <li key={strand.item.id} className="flex min-w-0 flex-wrap items-center gap-x-2">
            <PauseCircle className="size-3.5 shrink-0 text-muted" aria-hidden="true" />
            <ItemLink item={strand.item} />
            <span className="text-sm text-muted">{t(WAITS[strand.waits], { number: strand.pr_number ?? '' })}</span>
          </li>
        ))}
        {activity.manager && <ManagerRows manager={activity.manager} now={now} />}
        {activity.waiting > 0 && (
          <li className="flex items-center gap-2 text-sm text-muted">
            <Hourglass className="size-3.5 shrink-0" aria-hidden="true" />
            {tn('dashboard.agents.queued', activity.waiting)}
          </li>
        )}
      </ul>
    </li>
  );
}

function AgentsBlock({ agents }: { agents: AgentActivity[] }) {
  const now = useNow(agents.some((activity) => activity.running.length > 0 || (activity.manager?.round != null && isBusy(activity.manager.round))));
  const titleId = 'dashboard-agents';
  return (
    <section aria-labelledby={titleId} className="flex min-w-0 flex-col gap-3 rounded-card border border-line bg-surface p-4 shadow-elev-1">
      <h2 id={titleId} className="font-display text-base font-bold tracking-title text-ink">
        {t('dashboard.agents.title')}
      </h2>
      {agents.length === 0 ? (
        <EmptyState icon={Bot} title={t('dashboard.agents.empty.title')} description={t('dashboard.agents.empty.description')} />
      ) : (
        <ul className="flex flex-col gap-4">
          {agents.map((activity) => (
            <BotRows key={activity.bot.id} activity={activity} now={now} />
          ))}
        </ul>
      )}
    </section>
  );
}

/** Reloads the prop `agents` when a run or an item changed, once per burst. */
function useLiveAgents(): void {
  useEffect(() => {
    let timer: ReturnType<typeof setTimeout> | null = null;
    const stop = subscribeLive((event) => {
      const group = event.type.split('.')[0];
      // an answer opens the strand that waited for it before a run starts
      if (event.type === 'agent_run.log' || !(group === 'agent_run' || group === 'work_item' || group === 'question' || event.type === 'live.reconnected')) return;
      if (timer !== null) clearTimeout(timer);
      timer = setTimeout(() => router.reload({ only: ['agents'] }), LIVE_BURST_MS);
    });
    return () => {
      stop();
      if (timer !== null) clearTimeout(timer);
    };
  }, []);
}

export function DashboardScreen({ agents }: { agents: AgentActivity[] }) {
  useDocumentTitle(t('dashboard.title'));
  useLiveAgents();
  return (
    <div className="flex max-w-6xl flex-col gap-5">
      <h1 className="flex min-h-8 items-center font-display text-lg font-bold tracking-title text-ink">{t('dashboard.title')}</h1>
      <div className="grid items-start gap-5 lg:grid-cols-2">
        <TodoBlock />
        <AgentsBlock agents={agents} />
      </div>
    </div>
  );
}
