/*
 * The error toast of a failed change, one policy for the whole app (Ruling R12):
 * - a conflict that carries the stored state (409 with `current`) shows nothing: the caller shows its conflict banner
 * - any other refusal shows its cause, without a retry, which would only be refused again
 * - only errors worth repeating (the server failed with 5xx, or did not answer at all) offer "Try again"
 *
 * The optimistic item mutations use it, and so does `runWithUndo`. Screens call it for their own calls, one answer per
 * call: `settle(save.mutateAsync(vars), { onError: (error) => notifyError(title, error, retry) })`.
 *
 * Below that, what a refused call tells a form: the 422 field errors at their fields (spec 6.1) and the sentence for
 * everything else.
 */

import { ApiError } from '@/api/client';
import { toast } from '@/components/ui/toast';
import { t } from '@/lib/i18n';

/** Whether repeating can help: the server failed (5xx) or did not answer. A refusal (4xx) would be refused again. */
export function isTransient(error: unknown): boolean {
  return !(error instanceof ApiError) || error.status >= 500;
}

/** The cause in the language of the page: the API's own sentence, or what not getting an answer means (the browser's text is English). */
export function causeOf(error: unknown): string {
  return error instanceof ApiError ? error.message : t('errors.no_answer');
}

/** An error toast; `subject` keeps apart the same error about different things (two comments, F26). */
export function notifyError(title: string, error: unknown, retry?: () => void, subject?: string): void {
  if (error instanceof ApiError && error.status === 409 && error.current !== undefined) return;
  toast({
    title,
    subject,
    description: causeOf(error),
    tone: 'error',
    action: retry && isTransient(error) ? { label: t('common.retry'), onClick: retry } : undefined,
  });
}

/* ----------------------------------------------- what a refusal tells a form */

/** The first message per field of a 422, keyed by path (`identifier`, `settings.days`). Empty for any other error. */
export function fieldErrors(error: unknown): Record<string, string> {
  if (!(error instanceof ApiError) || error.status !== 422 || !error.errors) return {};
  return Object.fromEntries(Object.entries(error.errors).flatMap(([path, messages]) => (messages[0] ? [[path, messages[0]]] : [])));
}

/** The first message the server gave for one of the fields (`key`, `settings`, `options` …). */
export function fieldMessage(error: unknown, ...paths: string[]): string | undefined {
  if (!(error instanceof ApiError) || !error.errors) return undefined;
  for (const path of paths) {
    const message = error.errors[path]?.[0];
    if (message) return message;
  }
  return undefined;
}

/** Field messages for paths the form has no place for; they would be lost otherwise. */
export function unplacedMessages(error: unknown, placed: readonly string[]): string[] {
  if (!(error instanceof ApiError) || !error.errors) return [];
  return Object.entries(error.errors)
    .filter(([path]) => !placed.includes(path))
    .flatMap(([, messages]) => messages);
}

/** Whether a refusal is the 409 with this reason, e.g. `last_admin`. */
export function hasReason(error: unknown, reason: string): error is ApiError {
  return error instanceof ApiError && error.reason === reason;
}

/**
 * What a form shows as a notice: the server's sentence when there is no field it belongs to, otherwise nothing, because
 * the field shows it.
 */
export function noticeOf(error: unknown, placed: readonly string[]): string | null {
  if (!error) return null;
  if (error instanceof ApiError && error.status === 422) {
    const rest = unplacedMessages(error, placed);
    return rest.length > 0 ? rest.join(' ') : null;
  }
  return causeOf(error);
}
