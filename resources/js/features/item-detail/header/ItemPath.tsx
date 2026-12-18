/*
 * Where an item stands, on its page: the project, the parent item, the key. Two levels (spec 4.8): an item has at most
 * one parent, an epic, so the chain is the project and at most that epic; its key and title come with the item
 * (`item.parent`).
 */

import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { ItemKey } from '@/components/items/ItemKey';
import { ProjectBadge } from '@/components/ui/ProjectBadge';
import { Skeleton } from '@/components/ui/Skeleton';
import { t } from '@/lib/i18n';
import { paths } from '@/lib/links';
import type { Project, WorkItem } from '@/types';

export function ItemPath({ item, project }: { item: WorkItem; project: Project | undefined }) {
  const { parent } = item;
  return (
    <nav aria-label={t('items.detail.path')} className="min-w-0">
      <ol className="flex min-w-0 items-center gap-1.5 text-sm text-muted">
        <li className="flex min-w-0 shrink-0 items-center gap-1.5">
          {project ? (
            <Link
              href={paths.project(project.identifier)}
              className="flex min-h-6 items-center gap-1.5 rounded-chip hover:text-ink"
            >
              <ProjectBadge project={project} />
              <span className="max-w-40 truncate">{project.name}</span>
            </Link>
          ) : (
            <Skeleton className="h-4 w-28" />
          )}
          <ChevronRight className="size-3.5 shrink-0" aria-hidden="true" />
        </li>
        {parent && (
          <li className="flex min-w-0 items-center gap-1.5">
            <Link href={paths.item(parent.key)} className="flex min-h-6 min-w-0 items-center gap-1.5 rounded-chip text-muted hover:text-ink">
              <ItemKey value={parent.key} className="shrink-0 truncate" />
              <span className="min-w-0 truncate">{parent.title}</span>
            </Link>
            <ChevronRight className="size-3.5 shrink-0" aria-hidden="true" />
          </li>
        )}
        <li aria-current="page" className="shrink-0 text-ink">
          <ItemKey value={item.key} />
        </li>
      </ol>
    </nav>
  );
}
