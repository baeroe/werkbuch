/*
 * What a question of the activity said (WEBU-247): its situation and, once answered, the answer: the option chosen, the
 * text typed or, for a secret, the variable it set (the value is never in the question, WEBU-245), and the note.
 */

import { t } from '@/lib/i18n';
import type { Question } from '@/types';

export function QuestionAnswer({ question, answered }: { question: Question; answered: boolean }) {
  const option = question.options.find((candidate) => candidate.id === question.option_id);
  const variable = question.input?.kind === 'secret' ? question.input.variable : undefined;
  return (
    <div data-question-answer={question.id} className="mt-1 max-w-[65ch] rounded-ctl border border-line bg-sunken px-3 py-2 text-sm text-ink">
      <p className="whitespace-pre-line text-muted text-pretty">{question.summary}</p>
      {answered && (
        <dl className="mt-1 grid grid-cols-[auto_1fr] gap-x-2 gap-y-0.5">
          {option && (
            <>
              <dt className="text-muted">{t('questions.answer.option')}</dt>
              <dd className="font-medium">{option.label}</dd>
            </>
          )}
          {variable ? (
            <>
              <dt className="text-muted">{question.input!.label}</dt>
              <dd>{t('questions.answer.variable', { name: variable })}</dd>
            </>
          ) : (
            question.value !== null && (
              <>
                <dt className="text-muted">{question.input?.label}</dt>
                <dd className="whitespace-pre-line">{question.value}</dd>
              </>
            )
          )}
          {question.note !== null && (
            <>
              <dt className="text-muted">{t('questions.answer.note')}</dt>
              <dd className="whitespace-pre-line">{question.note}</dd>
            </>
          )}
        </dl>
      )}
    </div>
  );
}
