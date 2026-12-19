/*
 * The activity of an item (spec 4.10): its comments and its history in one timeline, newest first (WEBU-37, A690),
 * filtered to everything ("Alles"), the comments ("Kommentare") or the changes ("Änderungen"); the comment composer
 * stands on top, right under the heading, so writing and the newest entry are where the section begins. The runs of
 * agents (WEBU-28, spec 10.6) stand between them at the time they were queued (`RunLine`), and the filter "Aufträge"
 * shows only them; it is offered only where there are runs. A run that is asked for (the chip under the title) brings
 * a filter that hides runs back to "Alles".
 * - The whole history and every comment load (every page, `useActivity`): the server pages from the oldest entry on,
 *   and the newest must never be missing. The timeline shows the newest `SHOWN_LINES` lines (a comment is a line);
 *   "Mehr laden" under them shows the earlier ones, `SHOWN_LINES` at a time, and the focus moves to the first of them
 *   (a card itself, a change its line).
 * - A line that comes in on top (a comment sent here, a change of someone else, live) shows where it lands while the
 *   start of the list is in sight; further down, the view keeps the line being read in place (`useReadingPlace`, in
 *   every browser). Lines of the same filter that come in on top widen the window by as many, so
 *   the line at the bottom never drops out while it is read.
 * - A comment is a card (`CommentCard`) with its actions and reactions; one deleted while its undo toast stands is left
 *   out (`useHiddenComments`).
 * - Changes by the same account, made the same way for the same reason within five minutes, read as one line
 *   (`buildTimeline`, which reads oldest first and is turned around to show); every field change reads as old → new
 *   (`phrasesOf`), a reason stands under its line.
 * - The filter a person chooses holds for every item, page and preview (`filterMemory.ts`, WEBU-81). A link with
 *   `?activity=changes` wins for its visit without being remembered; on such a page a choice stays in the address too.
 * - The lines wait for the catalogs they take their names from (people, labels, resolutions, types, properties); a
 *   catalog that fails to load leaves its names as gone ("ein gelöschtes Label").
 * - A failed load says why with "Erneut versuchen"; a reload that fails keeps what was loaded.
 */

import { router, usePage } from '@inertiajs/react';
import { RotateCw } from 'lucide-react';
import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { useUserMap } from '@/components/fields/itemData';
import { Button } from '@/components/ui/Button';
import { SegmentedControl } from '@/components/ui/SegmentedControl';
import { Skeleton, SkeletonGroup } from '@/components/ui/Skeleton';
import { useLabels, useResolutions } from '@/hooks/catalog';
import { useAllUsers, useCurrentUser } from '@/hooks/users';
import { useProperties } from '@/hooks/properties';
import { useItemQuestions } from '@/hooks/questions';
import { useLiveGone } from '@/lib/liveGone';
import { useActivity } from '@/hooks/workItems';
import { useWorkItemTypes } from '@/hooks/workItemTypes';
import { t, tn } from '@/lib/i18n';
import type { AgentRun, WorkItemDetail } from '@/types';
import { RunLine } from '../agents/RunLine';
import { SHOW_RUNS_EVENT } from '../agents/runFocus';
import { CommentCard, useHiddenComments } from '../comments/CommentCard';
import { CommentComposer } from '../comments/CommentComposer';
import { Section, useDetail } from '../shared';
import { EventLine } from './EventLine';
import type { PhraseContext } from './phrases';
import { activityFilterKey, FILTERS, useRememberedActivityFilter, writeActivityFilter } from './filterMemory';
import { buildTimeline, type ActivityFilter, type TimelineEntry } from './timeline';
import { useReadingPlace } from './useReadingPlace';

/** Lines the timeline shows at first and adds with every "Mehr laden". */
export const SHOWN_LINES = 50;

const filterOf = (value: string | null): ActivityFilter => (FILTERS.includes(value as ActivityFilter) ? (value as ActivityFilter) : 'all');

/** The page's address with `activity` set to the filter (none for "Alles"); everything else of the query stays. */
function addressWith(url: string, filter: ActivityFilter): string {
  const address = new URL(url, window.location.origin);
  if (filter === 'all') address.searchParams.delete('activity');
  else address.searchParams.set('activity', filter);
  return `${address.pathname}${address.search}`;
}

/** The filter: the one the person chose last, unless the address of the page brings one (a link). */
function useFilter(): [ActivityFilter, (next: ActivityFilter) => void] {
  const { surface } = useDetail();
  const { url } = usePage();
  const key = activityFilterKey(useCurrentUser()?.id ?? '');
  const remembered = useRememberedActivityFilter(key);
  const linked = surface === 'page' ? new URL(url, window.location.origin).searchParams.get('activity') : null;
  const choose = (next: ActivityFilter) => {
    writeActivityFilter(key, next);
    // the address keeps a filter only where a link brought one: the remembered one needs none
    if (linked !== null) router.replace({ url: addressWith(url, next), preserveState: true, preserveScroll: true });
  };
  return [linked === null ? remembered : filterOf(linked), choose];
}

/** A line of the timeline, or a run of an agent placed at the time it was queued. */
type Line = TimelineEntry | { kind: 'run'; key: string; at: string; run: AgentRun };

/** Puts the runs between the lines by time, oldest first (the activity turns them around to show); "Kommentare" and "Änderungen" leave them out, "Aufträge" shows only them. */
export function withRuns(lines: readonly TimelineEntry[], runs: readonly AgentRun[], filter: ActivityFilter): Line[] {
  const runLines: Line[] = filter === 'all' || filter === 'runs' ? runs.map((run) => ({ kind: 'run', key: run.id, at: run.created_at ?? '', run })) : [];
  if (filter === 'runs') return runLines;
  return [...lines, ...runLines]
    .map((line, index) => ({ line, index }))
    .sort((a, b) => (a.line.at < b.line.at ? -1 : a.line.at > b.line.at ? 1 : a.index - b.index))
    .map(({ line }) => line);
}

/** `runs`: the runs of agents at the item, oldest first. */
export function Activity({ detail, runs = [] }: { detail: WorkItemDetail; runs?: readonly AgentRun[] }) {
  const { item } = detail;
  const activity = useActivity(item.id);
  const users = useUserMap();
  // a deleted item answers 404: its questions are not asked for again (as `Questions`)
  const gone = useLiveGone(item.id, item.project_id);
  const questions = useItemQuestions(item.id, { enabled: !gone });
  const catalogs = [useAllUsers(), useLabels(), useResolutions(), useWorkItemTypes(), useProperties()] as const;
  const [, labelsQuery, resolutionsQuery, typesQuery, propertiesQuery] = catalogs;
  const labels = labelsQuery.data?.items;
  const resolutions = resolutionsQuery.data?.items;
  const types = typesQuery.data?.items;
  const properties = propertiesQuery.data?.items;
  // the names come from the catalogs: until they answer, a line would call a label deleted (a failed one reads so)
  const named = catalogs.every((query) => !query.isPending);
  const [chosen, setFilter] = useFilter();
  // the filter "Aufträge" only where there are runs
  const filters = runs.length > 0 ? FILTERS : FILTERS.filter((value) => value !== 'runs');
  const filter: ActivityFilter = filters.includes(chosen) ? chosen : 'all';
  // a run is asked for (the chip under the title): a filter that hides runs goes back to "Alles"
  const hidesRuns = filter === 'comments' || filter === 'changes';
  const showAll = useRef(() => setFilter('all'));
  showAll.current = () => setFilter('all');
  useEffect(() => {
    if (!hidesRuns) return;
    const show = () => showAll.current();
    window.addEventListener(SHOW_RUNS_EVENT, show);
    return () => window.removeEventListener(SHOW_RUNS_EVENT, show);
  }, [hidesRuns]);
  const [shown, setShown] = useState(SHOWN_LINES);
  /** The lines shown at the last render, per filter: lines that come in on top widen the window, the last stays in. */
  const [counted, setCounted] = useState<{ filter: ActivityFilter; count: number } | null>(null);
  const list = useRef<HTMLOListElement>(null);

  const ctx: PhraseContext = {
    detail,
    users,
    labelName: (id) => labels?.find((label) => label.id === id)?.name ?? t('items.activity.unknown.label'),
    resolutionName: (id) => resolutions?.find((resolution) => resolution.id === id)?.label ?? t('items.activity.unknown.resolution'),
    typeName: (id) => types?.find((type) => type.id === id)?.name ?? t('items.activity.unknown.type'),
    propertyOf: (key) => properties?.find((property) => property.key === key),
    questions: new Map((questions.data?.items ?? []).map((question) => [question.id, question])),
  };

  const hidden = useHiddenComments();
  const entries = (activity.data ?? []).filter((entry) => !(entry.kind === 'comment' && hidden.has(entry.id)));
  const lines = withRuns(buildTimeline(entries, filter === 'runs' ? 'all' : filter), runs, filter);
  // a comment links its run only when the run is one of the item's (its line is there to jump to)
  const runIds = new Set(runs.map((run) => run.id));
  const ready = activity.data !== undefined && named;
  if (ready && (counted?.filter !== filter || counted.count !== lines.length)) {
    // new lines of the same filter (live, a comment sent) come in on top: the line at the bottom stays where it is read
    if (counted?.filter === filter && lines.length > counted.count) setShown((count) => count + lines.length - counted.count);
    setCounted({ filter, count: lines.length });
  }
  const earlier = Math.max(0, lines.length - shown);
  // newest first: the newest `shown` lines, turned around
  const newestFirst = lines.slice(earlier).reverse();
  /** The first line "Mehr laden" brings, to take the focus once it is drawn. */
  const reveal = useRef<number | null>(null);
  const showMore = () => {
    reveal.current = newestFirst.length;
    setShown((count) => count + SHOWN_LINES);
  };
  useLayoutEffect(() => {
    const index = reveal.current;
    if (index === null) return;
    reveal.current = null;
    // the earlier lines come under the ones read so far: reading goes on with the first of them (the button may go),
    // a card (comment, run) itself, a change its line
    const line = list.current?.children.item(index) as HTMLElement | null | undefined;
    const card = line?.querySelector<HTMLElement>(':scope > article') ?? line;
    if (card && !card.hasAttribute('tabindex')) card.tabIndex = -1;
    card?.focus();
  });
  useReadingPlace(list);

  return (
    <Section
      title={t('items.activity.title')}
      actions={
        <SegmentedControl
          label={t('items.activity.filter.label')}
          size="sm"
          value={filter}
          onValueChange={setFilter}
          options={filters.map((value) => ({ value, label: t(`items.activity.filter.${value}`) }))}
        />
      }
    >
      {/* on top: writing and the newest entry are where the section begins (WEBU-37) */}
      <CommentComposer item={item} />
      {activity.isError && !activity.data ? (
        <div role="alert" className="mt-3 flex flex-wrap items-center gap-2 rounded-ctl bg-danger-soft px-3 py-2 text-ui text-ink">
          <p className="min-w-0 flex-1 text-pretty">{t('items.activity.failed', { message: activity.error?.message ?? '' })}</p>
          <Button variant="secondary" size="sm" icon={RotateCw} pending={activity.isFetching} onClick={() => void activity.refetch()}>
            {t('common.retry')}
          </Button>
        </div>
      ) : !activity.data || !named ? (
        <SkeletonGroup label={t('items.activity.loading')} className="mt-3 flex flex-col gap-3">
          {[0, 1, 2].map((row) => (
            <div key={row} className="flex gap-2.5">
              <Skeleton className="size-5 rounded-full" />
              <Skeleton className="mt-1 h-3.5 w-3/4" />
            </div>
          ))}
        </SkeletonGroup>
      ) : lines.length === 0 ? (
        <p className="mt-2 text-ui text-muted">{t(`items.activity.empty.${filter}`)}</p>
      ) : (
        <>
          <ol
            ref={list}
            tabIndex={-1}
            aria-label={t('items.activity.list')}
            className="relative mt-3 flex flex-col gap-3 outline-none before:absolute before:top-3 before:bottom-3 before:left-2.5 before:border-l before:border-dashed before:border-line-strong"
          >
            {newestFirst.map((line) =>
              line.kind === 'comment' ? (
                <CommentCard key={line.key} comment={line.comment} item={item} runIds={runIds} />
              ) : line.kind === 'run' ? (
                <RunLine key={line.key} run={line.run} runs={runs} item={item} thread={detail.agent?.thread} />
              ) : (
                <EventLine key={line.key} line={line} ctx={ctx} hidden={hidden} />
              ),
            )}
          </ol>
          {earlier > 0 && (
            <div className="mt-3 flex flex-wrap items-center gap-2 pl-7.5">
              <Button variant="ghost" size="sm" onClick={showMore}>
                {t('items.activity.more')}
              </Button>
              <span className="text-sm text-muted">{tn('items.activity.earlier', earlier)}</span>
            </div>
          )}
        </>
      )}
    </Section>
  );
}
