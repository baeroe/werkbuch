/*
 * The head of the item detail (moodboard panel). In the preview the key, the project and the actions in one row
 * (watch, copy link, open as page, more, close); on the page the path (project, parent item, key) with the same
 * actions but "Als Seite öffnen". Until the item has loaded the preview's row holds a placeholder and its close button.
 */

import { Link } from '@inertiajs/react';
import { ChevronRight, X } from 'lucide-react';
import { cardEpic } from '@/components/items/ItemCard';
import { isPlainClick } from '@/components/items/ItemLink';
import { IconButton } from '@/components/ui/IconButton';
import { ProjectBadge } from '@/components/ui/ProjectBadge';
import { Skeleton } from '@/components/ui/Skeleton';
import { useProjects } from '@/hooks/projects';
import { t } from '@/lib/i18n';
import { paths } from '@/lib/links';
import { SHORTCUTS } from '@/lib/shortcuts/catalog';
import { useUiStore } from '@/store/ui';
import type { WorkItemDetail } from '@/types';
import type { DetailSurface } from '../shared';
import { CopyLinkButton, ItemMenu, OpenAsPage, WatchButton } from './ItemMenu';
import { ItemPath } from './ItemPath';

type ItemHeaderProps = {
  detail: WorkItemDetail | undefined;
  surface: DetailSurface;
  /** The preview's close button. */
  onClose?: () => void;
};

export function ItemHeader({ detail, surface, onClose }: ItemHeaderProps) {
  const projects = useProjects({ include_archived: true }).data?.items;
  const item = detail?.item;
  const project = item ? projects?.find((entry) => entry.id === item.project_id) : undefined;
  const epic = item ? cardEpic(item) : null;

  const actions = detail && item && (
    <>
      <WatchButton detail={detail} />
      <CopyLinkButton item={item} />
      {surface === 'peek' && <OpenAsPage item={item} />}
      <ItemMenu detail={detail} />
    </>
  );

  if (surface === 'page') {
    return (
      <div className="flex min-h-11 items-center gap-2">
        <ItemPath item={item!} project={project} />
        <div className="ml-auto flex shrink-0 items-center gap-0.5">{actions}</div>
      </div>
    );
  }

  return (
    <div className="flex h-11 shrink-0 items-center gap-2 border-b border-edge pr-2 pl-4">
      {detail && item ? (
        <>
          {project ? (
            <span className="flex min-w-0 items-center gap-1.5 text-sm text-muted" title={project.name}>
              <ProjectBadge project={project} />
              <span className="truncate">{project.name}</span>
            </span>
          ) : (
            <Skeleton className="h-4 w-28" />
          )}
          {/* the epic of a child, as the board's cards name it before their tab; a plain click opens it in the preview */}
          {epic && (
            <>
              <ChevronRight className="size-3.5 shrink-0 text-muted" aria-hidden="true" />
              <Link
                href={paths.item(epic.key)}
                data-peek-epic=""
                aria-label={t('items.card.part_of', { key: epic.key, title: epic.title })}
                title={`${epic.key} ${epic.title}`}
                onClick={(event) => {
                  if (!isPlainClick(event)) return;
                  event.preventDefault();
                  useUiStore.getState().openPeek(epic.id);
                }}
                className="flex min-h-6 min-w-0 items-center rounded-chip text-sm text-muted hover:text-ink"
              >
                <span className="min-w-0 truncate">{epic.title}</span>
              </Link>
            </>
          )}
        </>
      ) : (
        <Skeleton className="h-4 w-32" />
      )}
      <div className="ml-auto flex shrink-0 items-center gap-0.5">
        {actions}
        <IconButton icon={X} label={t('items.peek.close')} shortcut={SHORTCUTS['peek.close'].keys} onClick={onClose} />
      </div>
    </div>
  );
}
