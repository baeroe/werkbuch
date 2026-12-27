/*
 * An open question and its answer form (WEBU-247, spec `2026-12-18-zu-tun-und-klaus-design.md` 6.4): who asks whom, the
 * situation, the background folded, then the note and the answer. Each option is a button that sends itself with the
 * note; an input (a secret hidden as a password) sends with "Senden". It needs the question alone, not the item, so the
 * dashboard shows the same card (WEBU-249). Whoever may not answer (`answer_refusal`) reads why instead of the form,
 * whoever may not pick an option with an action (`refusal`, WEBU-258) reads why at its button; a failed action shows as
 * the notice of the form, the question stays open;
 * the asker may withdraw it. An option that approves a skill proposal (WEBU-311) says which projects it switches on and
 * the text of its version, from the option itself, so the person sees what a click approves. After an answer or a withdrawal the question is no longer open and its list drops it:
 * `onSettled` tells the place that shows it, so it can give the focus somewhere.
 */

import { ChevronRight, MessageCircleQuestion } from 'lucide-react';
import { useId, useState } from 'react';
import { useUserMap } from '@/components/fields/itemData';
import { Banner } from '@/components/ui/Banner';
import { Button } from '@/components/ui/Button';
import { Input } from '@/components/ui/Input';
import { Textarea } from '@/components/ui/Textarea';
import { toast } from '@/components/ui/toast';
import { RichTextView } from '@/editor/RichTextView';
import { useAnswerQuestion, useWithdrawQuestion } from '@/hooks/questions';
import { useCurrentUser } from '@/hooks/users';
import { fieldMessage, noticeOf, notifyError } from '@/lib/errors';
import { hasTranslation, t } from '@/lib/i18n';
import type { AnswerInput } from '@/api/questions';
import type { Question } from '@/types';

/** Why the reader may not answer, in their language (the code of the 403, WEBU-245). */
function refusalText(code: string): string {
  const key = `problem.reason.${code}`;
  return hasTranslation(key) ? t(key) : code;
}

export function QuestionCard({ question, onSettled }: { question: Question; onSettled?: () => void }) {
  const users = useUserMap();
  const me = useCurrentUser();
  const answer = useAnswerQuestion();
  const withdraw = useWithdrawQuestion();
  const [value, setValue] = useState('');
  const [note, setNote] = useState('');
  const [chosen, setChosen] = useState<string | null>(null);
  const titleId = useId();
  const nameOf = (id: string) => users.get(id)?.name ?? t('items.fields.property.unknown_person');
  const asker = question.asked_by === null ? 'werkbuch' : nameOf(question.asked_by);
  const addressee = nameOf(question.addressee_id);
  const input = question.input;
  const busy = answer.isPending || withdraw.isPending;
  const approvals = question.options.filter((option) => option.action === 'approve_skill');

  const send = (body: AnswerInput, option: string | null) => {
    setChosen(option);
    answer.mutate(
      { id: question.id, answer: { ...body, note: note.trim() === '' ? null : note } },
      {
        onSuccess: () => {
          toast({ tone: 'success', title: t('questions.card.sent') });
          onSettled?.();
        },
      },
    );
  };

  const field = (
    <>
      {input?.kind === 'textarea' ? (
        <Textarea label={input.label} name="value" value={value} error={fieldMessage(answer.error, 'value')} onChange={(event) => setValue(event.target.value)} />
      ) : input ? (
        <Input
          label={input.label}
          name="value"
          type={input.kind === 'secret' ? 'password' : 'text'}
          autoComplete={input.kind === 'secret' ? 'new-password' : 'off'}
          hint={input.kind === 'secret' ? t('questions.card.secret_hint', { name: input.variable ?? '' }) : undefined}
          value={value}
          error={fieldMessage(answer.error, 'value')}
          onChange={(event) => setValue(event.target.value)}
        />
      ) : null}
      <Input label={t('questions.card.note')} name="note" autoComplete="off" value={note} error={fieldMessage(answer.error, 'note')} onChange={(event) => setNote(event.target.value)} />
    </>
  );

  return (
    <section aria-labelledby={titleId} data-question-card={question.id} className="mt-3 rounded-card border border-line bg-surface px-4 py-3 shadow-elev-1">
      <h2 id={titleId} className="flex items-center gap-1.5 text-sm font-semibold text-ink">
        <MessageCircleQuestion className="size-4 shrink-0 text-accent-text" aria-hidden="true" />
        {t('questions.card.title', { asker, addressee })}
      </h2>
      <p className="mt-1.5 max-w-[65ch] text-md whitespace-pre-line text-ink text-pretty">{question.summary}</p>
      {question.background_json && (
        <details className="group mt-1.5 text-ui">
          <summary className="inline-flex min-h-6 cursor-pointer list-none items-center gap-1 rounded-chip text-muted hover:text-ink [&::-webkit-details-marker]:hidden">
            <ChevronRight className="size-3.5 shrink-0 transition-transform duration-120 group-open:rotate-90" aria-hidden="true" />
            {t('questions.card.background')}
          </summary>
          <div className="mt-1 rounded-ctl border border-line bg-sunken px-3 py-2">
            <RichTextView value={question.background_json} preset="comment" />
          </div>
        </details>
      )}
      {approvals.length > 0 && (
        <ul className="mt-2 flex flex-col gap-1.5 text-ui" data-question-skills>
          {approvals.map((option) => (
            <li key={option.id}>
              <span className="font-medium text-ink">{option.label}</span>
              <span className="text-muted">
                {' · '}
                {option.projects ? t('questions.card.skill_projects', { projects: option.projects.join(', ') }) : t('questions.card.skill_projects_default')}
              </span>
              {(option.body !== undefined || option.description !== undefined) && (
                <details className="group mt-1">
                  <summary className="inline-flex min-h-6 cursor-pointer list-none items-center gap-1 rounded-chip text-muted hover:text-ink [&::-webkit-details-marker]:hidden">
                    <ChevronRight className="size-3.5 shrink-0 transition-transform duration-120 group-open:rotate-90" aria-hidden="true" />
                    {t('questions.card.skill_version')}
                  </summary>
                  <div className="mt-1 rounded-ctl border border-line bg-sunken px-3 py-2 text-ink">
                    {option.description !== undefined && <p className="mb-1.5">{option.description}</p>}
                    {option.body !== undefined && <pre className="font-mono text-sm whitespace-pre-wrap">{option.body}</pre>}
                  </div>
                </details>
              )}
            </li>
          ))}
        </ul>
      )}
      {question.answer_refusal ? (
        <Banner className="mt-3" title={t('questions.card.cannot_answer')}>
          {refusalText(question.answer_refusal)}
        </Banner>
      ) : (
        <form
          className="mt-3 flex flex-col gap-3"
          onSubmit={(event) => {
            event.preventDefault();
            if (input && !busy) send({ value }, null);
          }}
        >
          {field}
          {noticeOf(answer.error, ['value', 'note']) && (
            <Banner tone="danger" role="alert" title={t('questions.card.failed')}>
              {noticeOf(answer.error, ['value', 'note'])}
            </Banner>
          )}
          <div className="flex flex-wrap items-center justify-end gap-2">
            {question.options.map((option) => (
              <Button
                key={option.id}
                variant={input ? 'secondary' : 'primary'}
                size="sm"
                pending={answer.isPending && chosen === option.id}
                disabled={busy && chosen !== option.id}
                disabledReason={option.refusal ? refusalText(option.refusal) : null}
                onClick={() => send({ option_id: option.id }, option.id)}
              >
                {option.label}
              </Button>
            ))}
            {input && (
              <Button
                type="submit"
                variant="primary"
                size="sm"
                pending={answer.isPending && chosen === null}
                disabledReason={input.refusal ? refusalText(input.refusal) : value.trim() === '' ? t('questions.card.value_empty') : null}
              >
                {t('questions.card.send')}
              </Button>
            )}
          </div>
        </form>
      )}
      {question.asked_by !== null && question.asked_by === me?.id && (
        <div className="mt-2 flex justify-end">
          <Button
            variant="ghost"
            size="sm"
            pending={withdraw.isPending}
            onClick={() =>
              withdraw.mutate(question.id, {
                onSuccess: () => {
                  toast({ title: t('questions.card.withdrawn') });
                  onSettled?.();
                },
                onError: (error) => notifyError(t('questions.card.withdraw_failed'), error),
              })
            }
          >
            {t('questions.card.withdraw')}
          </Button>
        </div>
      )}
    </section>
  );
}
