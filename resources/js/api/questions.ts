/*
 * Questions at work items (WEBU-244, spec `2026-12-18-zu-tun-und-klaus-design.md` 6): `/api/v1/work-items/{item}/questions`
 * and `/api/v1/questions/{question}`. Whoever may change the item asks, the person asked (or an org admin) answers, the
 * asker withdraws.
 */

import type { Question, TodoEntry } from '@/types';
import type { Page, PageArgs } from './client';
import { get, getPage, one, post } from './http';

const questionPath = (id: string) => `/questions/${encodeURIComponent(id)}`;

/** A page of the questions of an item, oldest first: open, answered and withdrawn ones. */
export function listQuestions(itemRef: string, args: PageArgs = {}): Promise<Page<Question>> {
  return getPage<Question>(`/work-items/${encodeURIComponent(itemRef)}/questions`, { ...args });
}

export interface AskInput {
  addressee_id: string;
  summary: string;
  background?: string | null;
  options?: Question['options'] | null;
  input?: Question['input'];
}

export function askQuestion(itemRef: string, input: AskInput): Promise<Question> {
  return one(post<{ data: Question }>(`/work-items/${encodeURIComponent(itemRef)}/questions`, input));
}

export interface AnswerInput {
  option_id?: string | null;
  value?: string | null;
  note?: string | null;
}

/** The answer to a secret becomes the project variable and is never answered back (`value` stays null). */
export function answerQuestion(id: string, answer: AnswerInput): Promise<Question> {
  return one(post<{ data: Question }>(`${questionPath(id)}/answer`, answer));
}

export function withdrawQuestion(id: string): Promise<Question> {
  return one(post<{ data: Question }>(`${questionPath(id)}/withdraw`));
}

/** „Zu tun“ of the reader (`GET /todo`, WEBU-248): open questions to them, then items an agent gave back; no pages. */
export async function listTodo(): Promise<TodoEntry[]> {
  return (await get<{ data: TodoEntry[] }>('/todo')).data;
}
