/*
 * The open questions of an item (WEBU-247), at the top of the detail above the description: each as a `QuestionCard`
 * (`features/questions`). Answered and withdrawn ones stand in the activity. A question asked, answered or withdrawn
 * elsewhere comes and goes live (`question.*`, hooks/live.ts). When the card with the focus goes, the focus goes to the
 * title of the same detail.
 */

import { useRef } from 'react';
import { QuestionCard } from '@/features/questions/QuestionCard';
import { useItemQuestions } from '@/hooks/questions';
import { focusWhenLost } from '@/lib/focusOrigin';
import { useLiveGone } from '@/lib/liveGone';
import type { ListedItem } from '@/types';

export function Questions({ item }: { item: Pick<ListedItem, 'id' | 'project_id'> }) {
  const gone = useLiveGone(item.id, item.project_id);
  const questions = useItemQuestions(item.id, { enabled: !gone });
  const root = useRef<HTMLDivElement>(null);
  const open = (questions.data?.items ?? []).filter((question) => question.state === 'open');
  if (open.length === 0) return null;
  // the detail is found while the card still stands: the list may be gone when the focus is lost
  const toTitle = () => {
    const detail = root.current?.closest('[data-item-detail]');
    focusWhenLost(() => detail?.querySelector<HTMLElement>('[data-item-title]'), 1000);
  };
  return (
    <div ref={root} data-questions="">
      {open.map((question) => (
        <QuestionCard key={question.id} question={question} onSettled={toTitle} />
      ))}
    </div>
  );
}
