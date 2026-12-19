/*
 * "Rückfrage stellen" (WEBU-247): asks one person of the project at an item, with buttons (one per line), an input or
 * both; a secret names the project variable its answer sets and takes no buttons (WEBU-245). Opened from the item menu
 * and the palette (`askQuestionAt`). What the server refuses stands at its field, the rest as a notice.
 */

import { useState, type RefObject } from 'react';
import { FormDialog } from '@/components/ui/FormDialog';
import { Input } from '@/components/ui/Input';
import { Select } from '@/components/ui/Select';
import { Textarea } from '@/components/ui/Textarea';
import { toast } from '@/components/ui/toast';
import { useAskQuestion } from '@/hooks/questions';
import { fieldMessage, noticeOf } from '@/lib/errors';
import { t } from '@/lib/i18n';
import type { ListedItem, Question } from '@/types';
import { useProjectPeople } from './itemData';

type Kind = NonNullable<Question['input']>['kind'] | 'none';

const KINDS: { value: Kind; label: () => string }[] = [
  { value: 'none', label: () => t('questions.ask.kind_none') },
  { value: 'text', label: () => t('questions.ask.kind_text') },
  { value: 'textarea', label: () => t('questions.ask.kind_textarea') },
  { value: 'secret', label: () => t('questions.ask.kind_secret') },
];
const OPTIONS = ['options', ...Array.from({ length: 6 }, (_, index) => `options.${index}.label`)];
const PLACED = ['addressee_id', 'summary', 'background', ...OPTIONS, 'input', 'input.kind', 'input.label', 'input.variable'];

type Props = {
  item: Pick<ListedItem, 'id' | 'key' | 'project_id'>;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  finalFocus?: RefObject<HTMLElement | null>;
};

export function AskQuestionDialog({ item, open, onOpenChange, finalFocus }: Props) {
  const ask = useAskQuestion();
  const { people } = useProjectPeople(item.project_id);
  const [addressee, setAddressee] = useState<string | null>(null);
  const [summary, setSummary] = useState('');
  const [background, setBackground] = useState('');
  const [options, setOptions] = useState('');
  const [kind, setKind] = useState<Kind>('none');
  const [label, setLabel] = useState('');
  const [variable, setVariable] = useState('');
  const secret = kind === 'secret';
  const error = ask.error;
  const optionsError = fieldMessage(error, ...OPTIONS);

  const submit = () => {
    const labels = secret ? [] : options.split('\n').map((line) => line.trim()).filter((line) => line !== '');
    ask.mutate(
      {
        work_item_id: item.id,
        input: {
          addressee_id: addressee ?? '',
          summary,
          background: background.trim() === '' ? null : background,
          options: labels.map((text, index) => ({ id: `o${index + 1}`, label: text })),
          input: kind === 'none' ? null : { kind, label, ...(secret ? { variable } : {}) },
        },
      },
      {
        onSuccess: () => {
          onOpenChange(false);
          toast({ tone: 'success', title: t('questions.ask.done', { key: item.key }) });
        },
      },
    );
  };

  return (
    <FormDialog
      open={open}
      onOpenChange={onOpenChange}
      title={t('questions.ask.title', { key: item.key })}
      description={t('questions.ask.description')}
      submitLabel={t('questions.ask.submit')}
      pending={ask.isPending}
      notice={noticeOf(error, PLACED)}
      onSubmit={submit}
      finalFocus={finalFocus}
    >
      <Select
        label={t('questions.ask.addressee')}
        options={(people ?? []).filter((person) => person.type === 'person').map((person) => ({ value: person.id, label: person.name }))}
        value={addressee}
        onValueChange={setAddressee}
        error={fieldMessage(error, 'addressee_id')}
      />
      <Textarea label={t('questions.ask.summary')} hint={t('questions.ask.summary_hint')} name="summary" maxLength={500} value={summary} error={fieldMessage(error, 'summary')} onChange={(event) => setSummary(event.target.value)} />
      <Textarea label={t('questions.ask.background')} name="background" value={background} error={fieldMessage(error, 'background')} onChange={(event) => setBackground(event.target.value)} />
      <Textarea
        label={t('questions.ask.options')}
        hint={secret ? t('questions.ask.options_secret') : t('questions.ask.options_hint')}
        name="options"
        disabled={secret}
        value={secret ? '' : options}
        error={optionsError}
        onChange={(event) => setOptions(event.target.value)}
      />
      <Select
        label={t('questions.ask.kind')}
        options={KINDS.map((entry) => ({ value: entry.value, label: entry.label() }))}
        value={kind}
        onValueChange={(value) => setKind((value ?? 'none') as Kind)}
        error={fieldMessage(error, 'input.kind', 'input')}
      />
      {kind !== 'none' && (
        <Input label={t('questions.ask.label')} name="input_label" autoComplete="off" value={label} error={fieldMessage(error, 'input.label')} onChange={(event) => setLabel(event.target.value)} />
      )}
      {secret && (
        <Input
          label={t('questions.ask.variable')}
          hint={t('questions.ask.variable_hint')}
          name="input_variable"
          autoComplete="off"
          spellCheck={false}
          value={variable}
          error={fieldMessage(error, 'input.variable')}
          onChange={(event) => setVariable(event.target.value)}
        />
      )}
    </FormDialog>
  );
}
