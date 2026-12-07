/*
 * "Zurückstellen" (WEBU-141): the item keeps its state and stays out of the lists until a day after today; a reason
 * becomes a comment of the person. Opened from the item page and the palette (`askDefer`), also to change the day of a
 * deferred item. A day of today or before is refused here already, the server says the same (`deferred_until`).
 */

import { useState, type RefObject } from 'react';
import { FormDialog } from '@/components/ui/FormDialog';
import { Input } from '@/components/ui/Input';
import { Textarea } from '@/components/ui/Textarea';
import { toast } from '@/components/ui/toast';
import { addDays } from '@/domain/tz';
import { fieldMessage, noticeOf } from '@/features/settings/frame/form';
import { useDeferWorkItem } from '@/hooks/workItems';
import { t } from '@/lib/i18n';
import type { ListedItem } from '@/types';
import { formatDay } from './format';
import { useToday } from './itemData';

type Props = {
  item: Pick<ListedItem, 'id' | 'key' | 'deferred_until'>;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  finalFocus?: RefObject<HTMLElement | null>;
};

export function DeferDialog({ item, open, onOpenChange, finalFocus }: Props) {
  const { today } = useToday();
  const defer = useDeferWorkItem();
  const deferred = item.deferred_until !== null && item.deferred_until > today;
  const [until, setUntil] = useState(deferred ? item.deferred_until! : '');
  const [reason, setReason] = useState('');
  const [missing, setMissing] = useState(false);

  const submit = () => {
    if (until === '' || until <= today) {
      setMissing(true);
      return;
    }
    defer.mutate(
      { id: item.id, until, reason },
      {
        onSuccess: () => {
          onOpenChange(false);
          toast({ title: t('items.defer.done', { key: item.key, day: formatDay(until) }) });
        },
      },
    );
  };

  return (
    <FormDialog
      open={open}
      onOpenChange={onOpenChange}
      title={t(deferred ? 'items.defer.change_title' : 'items.defer.title', { key: item.key })}
      description={t('items.defer.description')}
      submitLabel={t('items.defer.submit')}
      pending={defer.isPending}
      notice={noticeOf(defer.error, ['deferred_until', 'comment_json'])}
      onSubmit={submit}
      finalFocus={finalFocus}
    >
      <Input
        label={t('items.defer.until')}
        name="deferred_until"
        type="date"
        min={addDays(today, 1)}
        autoComplete="off"
        value={until}
        error={missing ? t('items.defer.until_missing') : fieldMessage(defer.error, 'deferred_until')}
        onChange={(event) => {
          setUntil(event.target.value);
          setMissing(false);
        }}
      />
      <Textarea label={t('items.defer.reason')} hint={t('items.defer.reason_hint')} name="reason" value={reason} error={fieldMessage(defer.error, 'comment_json')} onChange={(event) => setReason(event.target.value)} />
    </FormDialog>
  );
}
