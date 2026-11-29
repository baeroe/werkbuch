/*
 * An item key (or its tab) that copies the key when it is clicked (WEBU-41); a toast says it, the focus stays on the
 * button. Without a clipboard the key is selected for ⌘C.
 */

import type { ReactNode } from 'react';
import { cx } from '@/components/ui/cx';
import { toast } from '@/components/ui/toast';
import { copyOrSelect } from '@/features/settings/personal/clipboard';

export function CopyKey({ itemKey, className, tabIndex, children }: { itemKey: string; className?: string; tabIndex?: number; children: ReactNode }) {
  const label = `${itemKey} kopieren`;
  return (
    <button
      type="button"
      tabIndex={tabIndex}
      aria-label={label}
      title={label}
      className={cx('cursor-copy rounded-chip', className)}
      onClick={(event) => {
        // on a card the tab would otherwise open the item
        event.stopPropagation();
        void copyOrSelect(itemKey, event.currentTarget).then((result) =>
          toast(result === 'copied' ? { title: 'Kopiert', tone: 'success' } : { title: 'Nicht kopiert', description: 'Der Key ist markiert: kopiere ihn mit ⌘C.', tone: 'error' }),
        );
      }}
    >
      {children}
    </button>
  );
}
