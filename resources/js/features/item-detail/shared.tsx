/*
 * What the building blocks of the item detail share, in the preview (`ItemPeek`) and on the page (`ItemPage`):
 * - `DetailContext`: where the detail is shown and the actions the detail's shortcuts reach (the title registers `e`,
 *   the comment composer `m` and a comment's "Antworten", the relations `r`).
 * - `Section`: a titled part of the detail with actions on the right and a short note beside the heading.
 * - `LinkedItem`: another item in one line (status, key, title), a link that opens it where the detail is.
 * - `useUnsavedGuard`: while text is not saved yet, leaving or reloading the page asks first.
 * - `isGone`: whether a failed read means the item is gone for the reader.
 * - `useChildType`: the type a new child of the item takes ("Kind-Item anlegen …"), or why there is none.
 * - `useInstantDay`: the day of an instant (created, changed, archived) in the organisation's time zone (13c).
 */

import { createContext, useContext, useEffect, useId, type ReactNode, type RefObject } from 'react';
import { cx } from '@/components/ui/cx';
import { StatusIcon } from '@/components/ui/StatusIcon';
import { formatDay } from '@/components/fields/format';
import { useItemWorkflow } from '@/components/fields/itemData';
import { ItemKey } from '@/components/items/ItemKey';
import { ItemLink, linkFocusRing } from '@/components/items/ItemLink';
import { childTypeId } from '@/domain/hierarchy';
import { cachedZone } from '@/domain/tz';
import { useOrganization } from '@/hooks/organization';
import { useProjects } from '@/hooks/projects';
import { useWorkItemTypes } from '@/hooks/workItemTypes';
import { t } from '@/lib/i18n';
import { useUiStore } from '@/store/ui';
import type { ListedItem, User } from '@/types';

export type DetailSurface = 'peek' | 'page';

/** What the shortcuts of the detail start; each part registers its own while it is mounted. */
export interface DetailActions {
  editTitle?: () => void;
  /** Opens the comment composer; with an author, their mention goes to the end of the draft ("Antworten"). */
  writeComment?: (replyTo?: User) => void;
  addRelation?: () => void;
}

export interface DetailContextValue {
  surface: DetailSurface;
  actions: RefObject<DetailActions>;
}

export const DetailContext = createContext<DetailContextValue | null>(null);

export function useDetail(): DetailContextValue {
  const value = useContext(DetailContext);
  if (!value) throw new Error('useDetail needs an item detail around it');
  return value;
}

/**
 * The type a new child item of the project takes (`childTypeId`): the default type unless it is an epic. `reason` says
 * why there is none yet: the catalogs still load, or no enabled type may have a parent.
 */
export function useChildType(projectId: string): { typeId: string | null; reason: string | null } {
  const project = useProjects({ include_archived: true }).data?.items.find((entry) => entry.id === projectId);
  const types = useWorkItemTypes().data?.items;
  if (!project || !types) return { typeId: null, reason: t('items.detail.child.loading') };
  const typeId = childTypeId(project, types);
  return { typeId, reason: typeId ? null : t('items.hierarchy.no_child_type') };
}

/** Whether a failed read means the item is gone for the reader; it lives with `ApiError` (the editor reads it too). */
export { isGone } from '@/api/client';

/** Section headings sit one level below the item's title: h3 in the preview (h2 title), h2 on the page (h1). */
export function SectionHeading({ id, children, className }: { id: string; children: ReactNode; className?: string }) {
  const { surface } = useDetail();
  const Heading = surface === 'page' ? 'h2' : 'h3';
  return (
    <Heading id={id} className={cx(surface === 'page' ? 'font-display text-lg font-bold tracking-title text-ink' : 'text-sm font-semibold text-muted', className)}>
      {children}
    </Heading>
  );
}

type SectionProps = {
  title: ReactNode;
  /** Buttons on the right of the heading. */
  actions?: ReactNode;
  /** A short note beside the heading, e.g. the save state or a count. */
  aside?: ReactNode;
  children?: ReactNode;
  className?: string;
};

export function Section({ title, actions, aside, children, className }: SectionProps) {
  const headingId = useId();
  return (
    <section aria-labelledby={headingId} className={cx('mt-4 border-t border-edge pt-3', className)}>
      {/* actions that do not fit beside the heading (the four filters of the activity on a phone) wrap below it */}
      <div className="flex min-h-7 flex-wrap items-center gap-x-2 gap-y-1">
        <SectionHeading id={headingId}>{title}</SectionHeading>
        {aside && <div className="min-w-0 text-sm text-muted">{aside}</div>}
        {actions && <div className="ml-auto flex shrink-0 items-center gap-1">{actions}</div>}
      </div>
      {children}
    </section>
  );
}

/** Formats the day of an instant as the organisation counts days: 31.10.2026 (never in a fixed zone such as Berlin). */
export function useInstantDay(): (iso: string) => string {
  const zone = cachedZone(useOrganization().data.timezone);
  return (iso) => formatDay(zone.date(new Date(iso)));
}

/** While `active`, leaving or reloading the page asks first, so typed text is not lost on the way. */
export function useUnsavedGuard(active: boolean): void {
  useEffect(() => {
    if (!active) return;
    const warn = (event: BeforeUnloadEvent) => event.preventDefault();
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [active]);
}

type LinkedItemProps = {
  item: ListedItem;
  /** Controls after the title (remove, avatar); they sit above the link. */
  trailing?: ReactNode;
};

/**
 * Another item in one line: its status, key and title as a link that opens it in the preview, on the page as well as in
 * the preview (WEBU-82); a click with a modifier key leaves the browser to open the page.
 */
export function LinkedItem({ item, trailing }: LinkedItemProps) {
  const { workflow } = useItemWorkflow(item);
  const state = workflow?.states.find((entry) => entry.id === item.state_id);
  return (
    <div className={cx('relative flex min-h-11 min-w-0 items-center gap-2 rounded-ctl px-2 transition-colors duration-120 hover:bg-hover md:min-h-8', linkFocusRing)}>
      {state ? (
        <StatusIcon icon={state.icon} category={state.category} label={t('items.blocked.state', { state: state.name })} className="size-3.5 shrink-0" />
      ) : (
        <span className="size-3.5 shrink-0" aria-hidden="true" />
      )}
      <ItemLink
        item={item}
        onOpen={(id) => useUiStore.getState().openPeek(id)}
        className="flex min-w-0 flex-1 items-center gap-2 text-ui text-ink after:rounded-ctl"
      >
        <ItemKey value={item.key} className="text-sm text-muted" />
        <span className={cx('min-w-0 truncate', item.archived_at && 'text-muted')}>{item.title}</span>
      </ItemLink>
      {trailing && <div className="relative z-10 flex shrink-0 items-center gap-1">{trailing}</div>}
    </div>
  );
}
