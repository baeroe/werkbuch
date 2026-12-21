/*
 * What the forms of the settings screens have in common: edits layered over the data of the server, the focus on the
 * first field a refusal marked and when a row goes away, and the shortcut that saves. What a refusal tells a form is in
 * `@/lib/errors`.
 */

import { useCallback, useEffect, useMemo, useState, type RefObject } from 'react';
import { useShortcut } from '@/lib/shortcuts/useShortcut';

/* ------------------------------------------------------------------------- focus */

/** Puts the focus on the first field a 422 marked, so the person lands on what needs fixing. */
export function focusFirstInvalid(form: HTMLElement | null): void {
  form?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus();
}

const FOCUSABLE = 'button:not([disabled]):not([aria-disabled="true"]), [role="combobox"]:not([disabled]), a[href], input:not([disabled]):not([type="hidden"]), [tabindex="0"]';

/**
 * A row is going away (removed, and waiting out its undo time): the focus goes to the next row, or to the one before
 * when this is the last, and to `fallback` when it was the only one: the page itself by default, the control below the
 * list inside a dialog (the page lies behind it). So a person on the keyboard does not fall back to the top. Call it
 * with the row before it is hidden; `null` (the focus was not in a row) moves nothing.
 */
export function focusNeighbour(row: Element | null | undefined, fallback?: HTMLElement | null): void {
  if (!row) return;
  const neighbour = row.nextElementSibling ?? row.previousElementSibling;
  // after the next paint, when the row is out of the DOM and the target is where it will stay
  requestAnimationFrame(() => {
    const target = neighbour?.querySelector<HTMLElement>(FOCUSABLE) ?? fallback ?? document.getElementById('main');
    if (target?.isConnected) target.focus();
  });
}

/* ------------------------------------------------------------------------ drafts */

const same = (a: unknown, b: unknown) => JSON.stringify(a) === JSON.stringify(b);

export interface Draft<T> {
  /** The data of the server with the edits on top. */
  value: T;
  /** The fields whose edit differs from the server's data. */
  changed: (keyof T)[];
  dirty: boolean;
  set: (patch: Partial<T>) => void;
  /** Drops all edits: the form shows the server's data again. */
  reset: () => void;
  /** "Save" was pressed with nothing to save: true for a few seconds, so the form can say so. */
  quiet: boolean;
  tellNothingToSave: () => void;
}

/**
 * Edits layered over server data. Fields nobody touched follow the server (a live update shows), edited ones stay until
 * `reset` (after saving, or "Reset"). A screen that shows another record mounts the form under another `key`.
 */
export function useDraft<T extends object>(source: T): Draft<T> {
  const [edits, setEdits] = useState<Partial<T>>({});
  const [quiet, setQuiet] = useState(false);
  const value = useMemo(() => ({ ...source, ...edits }), [source, edits]);
  const changed = useMemo(() => (Object.keys(edits) as (keyof T)[]).filter((field) => !same(edits[field], source[field])), [source, edits]);
  const dirty = changed.length > 0;
  const set = useCallback((patch: Partial<T>) => setEdits((current) => ({ ...current, ...patch })), []);
  const reset = useCallback(() => setEdits({}), []);
  const tellNothingToSave = useCallback(() => setQuiet(true), []);

  // the note goes away by itself, and as soon as there is something to save
  useEffect(() => {
    if (!quiet) return;
    const timer = setTimeout(() => setQuiet(false), 3000);
    return () => clearTimeout(timer);
  }, [quiet]);
  useEffect(() => {
    if (dirty) setQuiet(false);
  }, [dirty]);

  return { value, changed, dirty, set, reset, quiet, tellNothingToSave };
}

export interface FieldErrorState {
  /** The message per field path, to hand to the `error` of the field. */
  errors: Record<string, string>;
  /** Shows the errors of a 422 and moves the focus to the first field that has one. */
  show: (errors: Record<string, string>) => void;
  /** An error goes away when its field is edited. */
  clear: (...paths: string[]) => void;
  clearAll: () => void;
}

/** The field errors of one form. `form` is the element that holds the fields, for the focus. */
export function useFieldErrors(form: RefObject<HTMLElement | null>): FieldErrorState {
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [shown, setShown] = useState(0);
  const show = useCallback((next: Record<string, string>) => {
    setErrors(next);
    setShown((count) => count + 1);
  }, []);
  // after the fields have drawn their error: a timer may come before that commit on a busy machine (WEBU-205)
  useEffect(() => {
    if (shown > 0) focusFirstInvalid(form.current);
  }, [form, shown]);
  const clear = useCallback(
    (...paths: string[]) =>
      setErrors((current) => (paths.some((path) => path in current) ? Object.fromEntries(Object.entries(current).filter(([path]) => !paths.includes(path))) : current)),
    [],
  );
  const clearAll = useCallback(() => setErrors({}), []);
  return { errors, show, clear, clearAll };
}

/** ⌘↵ saves the form that is on the page, from inside a field too. */
export function useSaveShortcut(form: RefObject<HTMLFormElement | null>, active: boolean): void {
  useShortcut('settings.save', () => form.current?.requestSubmit(), { when: () => active });
}
