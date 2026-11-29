/*
 * The filter of the activity a person chose last (WEBU-81): one for every item, page and preview alike, in a module
 * store with localStorage behind it like the layout of a list (`features/items/layoutMemory.ts`). Reading and writing
 * the storage may fail (private mode, a full quota): then the module store alone keeps it for this visit. A change of
 * the person forgets the module store (`drafts.onClear`).
 */

import { useSyncExternalStore } from 'react';
import { drafts } from '@/lib/drafts';
import type { ActivityFilter } from './timeline';

export const FILTERS: ActivityFilter[] = ['all', 'comments', 'changes', 'runs'];

/** The key of a person's filter of the activity. */
export const activityFilterKey = (userId: string) => `werkbuch.activity.${userId}`;

const memory = new Map<string, ActivityFilter>();
const listeners = new Set<() => void>();

drafts.onClear(() => {
  memory.clear();
  listeners.forEach((listener) => listener());
});

/** The filter remembered under `key`, else "Alles". */
export function readActivityFilter(key: string): ActivityFilter {
  if (memory.has(key)) return memory.get(key)!;
  let read: ActivityFilter = 'all';
  try {
    const stored = window.localStorage.getItem(key);
    if (FILTERS.includes(stored as ActivityFilter)) read = stored as ActivityFilter;
  } catch {
    // no storage: nothing remembered
  }
  memory.set(key, read);
  return read;
}

/** Remembers the filter under `key`; the same one again changes nothing. */
export function writeActivityFilter(key: string, filter: ActivityFilter): void {
  if (readActivityFilter(key) === filter) return;
  memory.set(key, filter);
  try {
    window.localStorage.setItem(key, filter);
  } catch {
    // the module store keeps it for this visit
  }
  listeners.forEach((listener) => listener());
}

function subscribe(listener: () => void): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

/** The filter remembered under `key`, else "Alles". */
export function useRememberedActivityFilter(key: string): ActivityFilter {
  return useSyncExternalStore(subscribe, () => readActivityFilter(key));
}
