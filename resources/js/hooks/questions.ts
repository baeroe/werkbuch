/*
 * Questions at work items (WEBU-247). Asking, answering and withdrawing wait for the server and then make the questions
 * and the activity stale (each is an event of the history); live does the same for the other screens (`hooks/live.ts`).
 * Shared by the item detail and the dashboard (WEBU-249).
 */

import { useQuery } from '@tanstack/react-query';
import { answerQuestion, askQuestion, listQuestions, listTodo, withdrawQuestion, type AnswerInput, type AskInput } from '@/api/questions';
import { qk } from './keys';
import { useApiMutation } from './mutation';
import { allPages } from './pages';

/** Every question of an item, oldest first (all pages). */
export function useItemQuestions(itemId: string | null | undefined, { enabled = true }: { enabled?: boolean } = {}) {
  return useQuery({
    queryKey: qk.questions.list({ item: itemId, pages: 'all' }),
    queryFn: () => allPages((cursor) => listQuestions(itemId!, { cursor })),
    enabled: !!itemId && enabled,
  });
}

/**
 * „Zu tun“ of the reader, for the dashboard and the count in the sidebar (one query for both). Live makes it stale on
 * `question.*`, `work_item.*` and the end of a run (`hooks/live.ts`).
 */
export function useTodo() {
  return useQuery({ queryKey: qk.todo.list({}), queryFn: listTodo });
}

const QUESTION_KEYS = [qk.questions.all, qk.activity.all, qk.todo.all] as const;

/** Variables: `{ work_item_id, input }`. */
export function useAskQuestion() {
  return useApiMutation(({ work_item_id, input }: { work_item_id: string; input: AskInput }) => askQuestion(work_item_id, input), QUESTION_KEYS);
}

/** Variables: `{ id, answer }`; an answered secret also changes the variables of the project. */
export function useAnswerQuestion() {
  return useApiMutation(({ id, answer }: { id: string; answer: AnswerInput }) => answerQuestion(id, answer), [...QUESTION_KEYS, qk.projectAgents.all]);
}

/** Variable: the question id. */
export function useWithdrawQuestion() {
  return useApiMutation(withdrawQuestion, QUESTION_KEYS);
}
