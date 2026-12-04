/*
 * The mark of an item deferred past today (WEBU-141): a clock and the day it is back, where a list shows deferred
 * items. From its day on the item is back and the mark is gone, also before the morning run has ended the deferral.
 */

import { Hourglass } from 'lucide-react';
import { formatDay } from '@/components/fields/format';
import { useToday } from '@/components/fields/itemData';
import { cx } from '@/components/ui/cx';
import { t } from '@/lib/i18n';
import type { ListedItem } from '@/types';

export function DeferredMark({ item, className }: { item: Pick<ListedItem, 'deferred_until'>; className?: string }) {
  const { today } = useToday();
  if (!item.deferred_until || item.deferred_until <= today) return null;
  return (
    <span data-deferred="" className={cx('inline-flex shrink-0 items-center gap-1 tabular-nums', className)}>
      <Hourglass className="size-3.5 shrink-0" aria-hidden="true" />
      {t('items.deferred.mark', { day: formatDay(item.deferred_until) })}
    </span>
  );
}
