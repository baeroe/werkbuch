/*
 * A choice a person made once and finds again on the next visit (WEBU-68, WEBU-81): the layout of each list, the filter
 * of the activity. Kept in localStorage behind `safeStorage` (refused storage keeps it until reload) and shared by every
 * component that reads the same key.
 */

import { useSyncExternalStore } from 'react';
import { safeStorage } from './storage';

const memory = new Map<string, string | null>();
const listeners = new Set<() => void>();

export function readRemembered(key: string): string | null {
  if (!memory.has(key)) memory.set(key, safeStorage.getItem(key) as string | null);
  return memory.get(key)!;
}

export function remember(key: string, value: string): void {
  if (readRemembered(key) === value) return;
  memory.set(key, value);
  safeStorage.setItem(key, value);
  listeners.forEach((listener) => listener());
}

/** Forgets what the module holds (tests start from the storage again). */
export function forgetRemembered(): void {
  memory.clear();
}

function subscribe(listener: () => void) {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

/** The value remembered under `key`, or null. */
export function useRemembered(key: string): string | null {
  return useSyncExternalStore(subscribe, () => readRemembered(key));
}
