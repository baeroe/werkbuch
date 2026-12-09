import { afterEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/api/client';
import { currentToasts, resetToasts, runToastAction } from '@/components/ui/toast';
import en from '../../../lang/en.json';
import { initI18n } from './i18n';
import { causeOf, fieldErrors, fieldMessage, hasReason, isTransient, noticeOf, notifyError, unplacedMessages } from './errors';

afterEach(() => resetToasts());

const newest = () => currentToasts().at(-1);
const refusal = (status: number, errors?: Record<string, string[]>, reason = 'validation_failed', detail?: string) => new ApiError({ status, reason, errors, detail });

describe('notifyError', () => {
  it('names the cause of a refusal and offers no retry, which would only be refused again', () => {
    const retry = vi.fn();

    notifyError('Statuswechsel nicht gespeichert', new ApiError({ status: 409, reason: 'transition_not_allowed', detail: 'Von Todo geht es nicht direkt nach Done.' }), retry);

    expect(newest()).toMatchObject({ title: 'Statuswechsel nicht gespeichert', description: 'Von Todo geht es nicht direkt nach Done.', tone: 'error' });
    expect(newest()?.action).toBeUndefined();
  });

  it('offers "Erneut versuchen" when the server failed or did not answer, and the button repeats the call', () => {
    const retry = vi.fn();

    notifyError('Löschen fehlgeschlagen', new ApiError({ status: 503, reason: 'simulated', detail: 'Simulierter Serverfehler.' }), retry);
    expect(newest()?.action?.label).toBe('Erneut versuchen');
    runToastAction(newest()!.id);
    expect(retry).toHaveBeenCalledTimes(1);

    // no answer at all: the browser's English message is no text for people
    notifyError('Löschen fehlgeschlagen', new TypeError('Failed to fetch'), retry);
    expect(newest()).toMatchObject({ description: 'Der Server hat nicht geantwortet.', action: { label: 'Erneut versuchen' } });
  });

  it('speaks the language of the page', () => {
    initI18n({ locale: 'en', translations: en });

    notifyError('Could not delete', new TypeError('Failed to fetch'), vi.fn());

    expect(newest()).toMatchObject({ title: 'Could not delete', description: 'The server did not answer.', action: { label: 'Try again' } });
  });

  it('offers no retry when there is nothing to repeat', () => {
    notifyError('Löschen fehlgeschlagen', new TypeError('Failed to fetch'));

    expect(newest()?.action).toBeUndefined();
  });

  it('stays silent on a conflict that carries the stored state: the caller shows its conflict banner', () => {
    notifyError('Beschreibung nicht gespeichert', new ApiError({ status: 409, reason: 'description_conflict', extensions: { current: { title: 'neu' } } }), vi.fn());
    expect(currentToasts()).toHaveLength(0);

    // a conflict without the stored state has no banner to show it, so it gets the toast
    notifyError('Archivieren nicht gespeichert', new ApiError({ status: 409, reason: 'not_closed', detail: 'Nur geschlossene Items lassen sich archivieren.' }));
    expect(currentToasts()).toHaveLength(1);
  });
});

describe('isTransient', () => {
  it('is true for a failing server and for no answer at all, false for a refusal', () => {
    expect(isTransient(new ApiError({ status: 500, reason: 'server_error' }))).toBe(true);
    expect(isTransient(new ApiError({ status: 503, reason: 'service_unavailable' }))).toBe(true);
    expect(isTransient(new TypeError('Failed to fetch'))).toBe(true);
    expect(isTransient(new ApiError({ status: 422, reason: 'validation_failed' }))).toBe(false);
    expect(isTransient(new ApiError({ status: 409, reason: 'conflict' }))).toBe(false);
    expect(isTransient(new ApiError({ status: 404, reason: 'not_found' }))).toBe(false);
  });
});

describe('what a refusal tells a form', () => {
  it('fieldErrors takes the first message per field of a 422, and nothing from any other error', () => {
    expect(fieldErrors(refusal(422, { identifier: ['Vergeben.', 'Zu lang.'], 'settings.days': ['Zu klein.'], name: [] }))).toEqual({
      identifier: 'Vergeben.',
      'settings.days': 'Zu klein.',
    });
    expect(fieldErrors(refusal(409, { identifier: ['Vergeben.'] }))).toEqual({});
    expect(fieldErrors(refusal(422))).toEqual({});
    expect(fieldErrors(new Error('offline'))).toEqual({});
    expect(fieldErrors(null)).toEqual({});
  });

  it('fieldMessage gives the first message of the first path that has one', () => {
    const error = refusal(422, { key: [], options: ['Doppelt.', 'Leer.'], settings: ['Falsch.'] });

    expect(fieldMessage(error, 'key', 'options')).toBe('Doppelt.');
    expect(fieldMessage(error, 'settings', 'options')).toBe('Falsch.');
    expect(fieldMessage(error, 'key', 'unknown')).toBeUndefined();
    expect(fieldMessage(refusal(409), 'key')).toBeUndefined();
    expect(fieldMessage(new Error('offline'), 'key')).toBeUndefined();
  });

  it('unplacedMessages keeps the messages of the fields the form has no place for', () => {
    const error = refusal(422, { name: ['Fehlt.'], 'rules.0.trigger': ['Unbekannt.', 'Doppelt.'], 'rules.1.action': ['Leer.'] });

    expect(unplacedMessages(error, ['name'])).toEqual(['Unbekannt.', 'Doppelt.', 'Leer.']);
    expect(unplacedMessages(error, ['name', 'rules.0.trigger', 'rules.1.action'])).toEqual([]);
    expect(unplacedMessages(refusal(500), [])).toEqual([]);
    expect(unplacedMessages('boom', [])).toEqual([]);
  });

  it('causeOf is the sentence of the API, or what no answer at all means', () => {
    expect(causeOf(refusal(503, undefined, 'service_unavailable', 'Der Server ist in Wartung.'))).toBe('Der Server ist in Wartung.');
    expect(causeOf(new TypeError('Failed to fetch'))).toBe('Der Server hat nicht geantwortet.');
  });

  it('hasReason knows the 409 by its reason', () => {
    expect(hasReason(refusal(409, undefined, 'last_admin'), 'last_admin')).toBe(true);
    expect(hasReason(refusal(409, undefined, 'last_admin'), 'other')).toBe(false);
    expect(hasReason(new Error('last_admin'), 'last_admin')).toBe(false);
  });

  it('noticeOf collects what has no place at a field, and says nothing when the fields show it all', () => {
    expect(noticeOf(null, [])).toBeNull();
    expect(noticeOf(undefined, [])).toBeNull();
    expect(noticeOf(refusal(422, { name: ['Fehlt.'], base: ['Zu viele.', 'Zu laut.'], other: ['Falsch.'] }), ['name'])).toBe('Zu viele. Zu laut. Falsch.');
    expect(noticeOf(refusal(422, { name: ['Fehlt.'] }), ['name'])).toBeNull();
    expect(noticeOf(refusal(409, undefined, 'last_admin', 'Das ist der letzte Admin.'), ['name'])).toBe('Das ist der letzte Admin.');
    expect(noticeOf(new TypeError('Failed to fetch'), [])).toBe('Der Server hat nicht geantwortet.');
  });
});
