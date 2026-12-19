/*
 * The item detail, shared by the preview and the page (spec 5.2).
 * - `ItemDetailProvider` goes around a whole detail (header and body): where it is shown and the actions of its
 *   shortcuts, registered here in detail scope: `e` edits the title, `m` writes a comment, `r` adds a relation. The
 *   screens key it by the item, so nothing of one item's drafts carries over to the next (an unsent comment waits in
 *   `lib/drafts.ts` for its own item). With `itemId` it holds the item's live channel (`useLiveItem`). On the page `e`
 *   and `m` always act; in the preview only while the focus is in its panel or nowhere in particular
 *   (`previewKeysAct`), so the screen beside it keeps the key otherwise. `r` always acts, as in the clickdummy: no
 *   screen beside a preview binds it.
 * - `ItemBody`: the title, the archived, deferred (WEBU-141) and blocked notes, what an agent does at the item (the chip "Kira arbeitet" and
 *   the notices that need a person, WEBU-28), the open questions (WEBU-247), the fields, the description, the properties placed below it (WEBU-6),
 *   the children, the relations, the pull requests (WEBU-28), the wiki pages that name the item (only when there are
 *   some), the files, the activity (comments, history and the runs of agents, with the comment composer on top, newest first). In the preview one column, as in the
 *   moodboard panel; on the page the fields stand in a column on the right from lg on (they stay in view while the
 *   main column scrolls), below lg they follow the title. The reading order is the same everywhere.
 */

import { useMemo, useRef, type ReactNode, type RefObject } from 'react';
import { useItemRuns } from '@/hooks/runs';
import { BlockedHint } from '@/components/items/BlockedHint';
import { Banner } from '@/components/ui/Banner';
import { previewKeysAct } from '@/components/fields/commands/context';
import { useLiveItem } from '@/hooks/live';
import { t } from '@/lib/i18n';
import { useLiveGone } from '@/lib/liveGone';
import { useShortcut } from '@/lib/shortcuts/useShortcut';
import { useUiStore } from '@/store/ui';
import type { WorkItemDetail } from '@/types';
import { Activity } from './activity/Activity';
import { AgentNotice } from './agents/AgentNotice';
import { PullRequests } from './agents/PullRequests';
import { Attachments } from './Attachments';
import { Children } from './Children';
import { Description } from './Description';
import { FieldsPanel, Properties } from './FieldsPanel';
import { ArchivedNote } from './header/ArchivedNote';
import { DeferredNote } from './header/DeferredNote';
import { ItemTitle } from './header/ItemTitle';
import { Questions } from './Questions';
import { Relations } from './Relations';
import { WikiPages } from './WikiPages';
import { DetailContext, type DetailActions, type DetailContextValue, type DetailSurface } from './shared';

type ItemDetailProviderProps = {
  surface: DetailSurface;
  /** The preview's panel (`PeekHost`): with the focus inside, the preview's e and m act (see `previewKeysAct`). */
  panel?: RefObject<HTMLElement | null>;
  /** The item shown: its live channel is held while the detail is (its comments arrive there, A227). */
  itemId?: string;
  children: ReactNode;
};

export function ItemDetailProvider({ surface, panel, itemId, children }: ItemDetailProviderProps) {
  useLiveItem(itemId ?? null);
  const actions = useRef<DetailActions>({});
  const context = useMemo<DetailContextValue>(() => ({ surface, actions }), [surface]);
  useShortcut('item.title', () => actions.current.editTitle?.(), {
    instance: surface,
    when: surface === 'peek' ? () => previewKeysAct(panel) : undefined,
  });
  useShortcut('item.comment', () => actions.current.writeComment?.(), {
    instance: surface,
    when: surface === 'peek' ? () => previewKeysAct(panel) : undefined,
  });
  useShortcut('item.relation', () => actions.current.addRelation?.(), { instance: surface });
  return <DetailContext.Provider value={context}>{children}</DetailContext.Provider>;
}

/** A live message said the item or its project was deleted: the page keeps what it shows and says so (A298, F36). */
function DeletedNote({ itemId, projectId }: { itemId: string; projectId: string }) {
  if (!useLiveGone(itemId, projectId)) return null;
  return <Banner tone="danger" role="status" title={t('items.detail.deleted.title')} className="mt-3" />;
}

export function ItemBody({ detail, surface }: { detail: WorkItemDetail; surface: DetailSurface }) {
  const { item } = detail;
  // only an item with runs asks for them; a run queued later reloads the detail first (`agent_run.*`, hooks/live.ts)
  const gone = useLiveGone(item.id, item.project_id);
  const runsQuery = useItemRuns(item.id, { enabled: (detail.agent?.runs ?? 0) > 0 && !gone });
  // the server lists the newest first; the activity and the notices read them oldest first
  const runs = useMemo(() => [...(runsQuery.data?.items ?? [])].reverse(), [runsQuery.data]);
  const head: ReactNode = (
    <>
      <ItemTitle item={item} />
      <DeletedNote itemId={item.id} projectId={item.project_id} />
      <ArchivedNote item={item} />
      <DeferredNote item={item} />
      <BlockedHint item={item} variant="banner" onOpen={(id) => useUiStore.getState().openPeek(id)} className="mt-3" />
      <AgentNotice item={item} runs={runs} agent={detail.agent} links={detail.links ?? []} />
      <Questions item={item} />
    </>
  );
  const main: ReactNode = (
    <>
      <Description detail={detail} />
      <Properties detail={detail} placement="body" />
      <Children detail={detail} />
      <Relations detail={detail} />
      <PullRequests item={item} links={detail.links ?? []} repository={detail.agent?.repository ?? false} runs={runs} />
      <WikiPages detail={detail} />
      <Attachments detail={detail} />
      <Activity detail={detail} runs={runs} />
    </>
  );

  if (surface === 'peek') {
    return (
      <div data-item-detail="" className="flex flex-col px-5 pt-4 pb-6">
        {head}
        <div className="mt-4">
          <FieldsPanel detail={detail} />
        </div>
        {main}
      </div>
    );
  }
  return (
    <div data-item-detail="" className="grid gap-x-8 lg:grid-cols-[minmax(0,1fr)_19rem] lg:[grid-template-areas:'head_side'_'main_side']">
      <div className="min-w-0 lg:[grid-area:head]">{head}</div>
      <aside
        aria-label={t('items.detail.fields.label')}
        className="mt-4 min-w-0 lg:sticky lg:top-4 lg:mt-0 lg:self-start lg:border-l lg:border-edge lg:pl-6 lg:[grid-area:side]"
      >
        <FieldsPanel detail={detail} />
      </aside>
      <div className="min-w-0 lg:[grid-area:main]">{main}</div>
    </div>
  );
}
