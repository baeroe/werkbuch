/*
 * Deferred (WEBU-141): the item keeps its state and is out of the lists until its day. Who may change the item can
 * change the day or end the deferral right here. From its day on the item is back and the note is gone, also before
 * the morning run has ended the deferral. When "Aufheben" takes the note away, the focus goes to the title.
 */

import { CalendarOff, Hourglass, Pencil } from 'lucide-react';
import { formatDay } from '@/components/fields/format';
import { askDefer } from '@/components/fields/ItemDialogs';
import { useEditReason, useToday } from '@/components/fields/itemData';
import { toast } from '@/components/ui/toast';
import { useSettle } from '@/hooks/mutation';
import { useUpdateWorkItem } from '@/hooks/workItems';
import { focusWhenLost } from '@/lib/focusOrigin';
import { t } from '@/lib/i18n';
import type { WorkItem } from '@/types';

const BUTTON =
  'inline-flex h-11 shrink-0 cursor-pointer items-center gap-1.5 rounded-ctl border border-line-strong bg-surface px-2.5 text-sm font-semibold text-ink shadow-elev-1 transition-colors duration-120 hover:bg-sunken md:h-7';

export function DeferredNote({ item }: { item: WorkItem }) {
  const { today } = useToday();
  const editReason = useEditReason(item);
  const settle = useSettle();
  const update = useUpdateWorkItem();
  if (!item.deferred_until || item.deferred_until <= today) return null;
  const lift = (detail: Element | null) => {
    settle(update.mutateAsync({ id: item.id, patch: { deferred_until: null } }), {
      onSuccess: () => toast({ title: t('items.defer.lifted', { key: item.key }), tone: 'success' }),
    });
    // the note goes when the change is drawn, which may wait for more than a frame: watch for a while
    focusWhenLost(() => detail?.querySelector<HTMLElement>('[data-item-title]'), 2000);
  };
  return (
    <div role="status" data-deferred-note="" className="mt-3 flex flex-wrap items-center gap-x-3 gap-y-2 rounded-ctl bg-sunken px-3 py-2">
      <Hourglass className="size-4 shrink-0 text-muted" aria-hidden="true" />
      <p className="min-w-0 flex-1 text-ui text-pretty text-ink">
        <span className="font-semibold">{t('items.deferred.mark', { day: formatDay(item.deferred_until) })}</span> {t('items.deferred.description')}
      </p>
      {!editReason && (
        // on a phone the buttons take a line of their own: beside them the sentence would be a column of single words
        <span className="flex shrink-0 gap-2 max-sm:basis-full max-sm:pl-7">
          <button type="button" onClick={() => askDefer(item)} className={BUTTON}>
            <Pencil className="size-4 text-muted" aria-hidden="true" />
            {t('items.defer.change')}
          </button>
          <button type="button" disabled={update.isPending} onClick={(event) => lift(event.currentTarget.closest('[data-item-detail]'))} className={BUTTON}>
            <CalendarOff className="size-4 text-muted" aria-hidden="true" />
            {t('items.defer.lift')}
          </button>
        </span>
      )}
    </div>
  );
}
