/*
 * The layout each list was last shown in (WEBU-68): per person and list (a built-in list, a project, a view), in a module
 * store with localStorage behind it, like the open pages of a wiki (`features/wiki/expanded.ts`). A list without one
 * shows its own default. Reading and writing the storage may fail (private mode, a full quota): then the module store
 * alone keeps it for this visit. A change of the person forgets the module store (`drafts.onClear`).
 *
 * The rest of the display (grouping, sorting, fields, sub-items, empty columns) is remembered the same way for the
 * built-in lists and the projects (WEBU-92), never for a view (it keeps what it saved). It is stored in the form of the
 * address (`encodeViewState`) and read back through `decodeViewState`, so what cannot be read falls out.
 */

import { useMemo, useSyncExternalStore } from 'react';
import { decodeViewState, encodeViewState, LAYOUTS } from '@/domain/viewState';
import { drafts } from '@/lib/drafts';
import type { Display } from '@/types';

type Layout = Display['layout'];

const PREFIX_OF_KEYS = 'werkbuch.layout.';
const PREFIX_OF_DISPLAYS = 'werkbuch.display.';

/** The key of a person's layout of a list: `my`, `created`, `subscribed`, `project:<ULID>`, `view:<ULID>`. */
export const layoutKey = (userId: string, list: string) => `${PREFIX_OF_KEYS}${userId}.${list}`;

/** The key of a person's display of a list: `my`, `created`, `subscribed`, `project:<ULID>`. */
export const displayKey = (userId: string, list: string) => `${PREFIX_OF_DISPLAYS}${userId}.${list}`;

const memory = new Map<string, string | null>();
const listeners = new Set<() => void>();

drafts.onClear(() => {
  memory.clear();
  listeners.forEach((listener) => listener());
});

const isLayout = (value: unknown): value is Layout => (LAYOUTS as readonly unknown[]).includes(value);

function read(key: string): string | null {
  if (memory.has(key)) return memory.get(key)!;
  let stored: string | null = null;
  try {
    stored = window.localStorage.getItem(key);
  } catch {
    // no storage: nothing remembered
  }
  memory.set(key, stored);
  return stored;
}

function write(key: string, value: string): void {
  if (read(key) === value) return;
  memory.set(key, value);
  try {
    window.localStorage.setItem(key, value);
  } catch {
    // the module store keeps it for this visit
  }
  listeners.forEach((listener) => listener());
}

/** The layout remembered under `key`, or null. */
export function readLayout(key: string): Layout | null {
  const stored = read(key);
  return isLayout(stored) ? stored : null;
}

/** Remembers the layout under `key`; the same one again changes nothing. */
export const writeLayout = (key: string, layout: Layout): void => write(key, layout);

/** The display remembered under `key` (without the layout), or null; parts that cannot be read are left out. */
export function readDisplay(key: string): Partial<Display> | null {
  const stored = read(key);
  return stored === null ? null : (decodeViewState(stored).display ?? null);
}

/** Remembers the display under `key`, all of it but the layout. */
export const writeDisplay = (key: string, display: Display): void => write(key, encodeViewState({ display }));

function subscribe(listener: () => void): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

/** The layout remembered under `key`, or null; null as the key reads nothing. */
export function useRememberedLayout(key: string | null): Layout | null {
  return useSyncExternalStore(subscribe, () => (key === null ? null : readLayout(key)));
}

/** The display remembered under `key`, or null; null as the key reads nothing. */
export function useRememberedDisplay(key: string | null): Partial<Display> | null {
  // the stored text is the snapshot (stable), its reading follows from it
  const stored = useSyncExternalStore(subscribe, () => (key === null ? null : read(key)));
  return useMemo(() => (key === null || stored === null ? null : readDisplay(key)), [key, stored]);
}
