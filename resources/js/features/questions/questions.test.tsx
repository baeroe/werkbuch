/*
 * The question card and the dialog that asks one (WEBU-247) against a fake REST API: answering with a button and a
 * note, with a secret that is hidden, why someone may not answer, withdrawing as the asker, a refusal at its field;
 * asking with buttons, with a secret and the field errors of the server.
 */

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { AskQuestionDialog } from '@/components/fields/AskQuestionDialog';
import { askQuestionAt, ItemDialogsHost } from '@/components/fields/ItemDialogs';
import { currentToasts, resetToasts } from '@/components/ui/toast';
import { preloadEditor } from '@/editor/RichTextEditor';
import { mockApi, type MockApi, type MockRoute } from '@/test/api';
import { ida, lene, list, makeQuestion, mara, organization } from '@/test/fixtures';
import type { Question, User } from '@/types';
import { QuestionCard } from './QuestionCard';

let signedIn: User = lene;

vi.mock('@inertiajs/react', () => ({
  usePage: () => ({ props: { auth: { user: signedIn, permissions: [] }, organization }, url: '/items/WEB-48' }),
  router: { visit: vi.fn(), replace: vi.fn(), on: () => () => {} },
}));

// the background shows in the read-only editor
beforeAll(() => preloadEditor());

let api: MockApi | undefined;

afterEach(() => {
  api?.restore();
  api = undefined;
  signedIn = lene;
  resetToasts();
});

function renderWith(node: ReactNode, routes: Record<string, MockRoute> = {}) {
  api = mockApi({
    'GET /api/v1/users': () => ({ body: list([mara, ida, lene]) }),
    'GET /api/v1/projects/p_web/members': () => ({ body: list([{ project_id: 'p_web', user_id: 'u_lene', role: 'member' }]) }),
    ...routes,
  });
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}>{node}</QueryClientProvider>);
}

const sent = (method: string, path: string) => api!.calls.filter((call) => call.method === method && call.url === path).map((call) => call.body);
const answered = (question: Question, answer: Partial<Question>): MockRoute => () => ({ body: { data: { ...question, state: 'answered', ...answer } } });

describe('QuestionCard', () => {
  it('answers with a button and the note, and tells who asked whom', async () => {
    const user = userEvent.setup();
    const question = makeQuestion({ background: 'Mehr dazu', background_json: { type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text: 'Mehr dazu' }] }] } });
    const onSettled = vi.fn();
    renderWith(<QuestionCard question={question} onSettled={onSettled} />, { 'POST /api/v1/questions/q_1/answer': answered(question, { option_id: 'no' }) });

    expect(await screen.findByRole('heading', { name: 'Rückfrage von Ida Brenner an Lene Vogt' })).toBeTruthy();
    expect(screen.getByText('Soll der Newsletter-Block auf die Startseite?')).toBeTruthy();
    // the background is folded
    expect(screen.getByText('Hintergrund').closest('details')?.open).toBe(false);
    await user.type(screen.getByRole('textbox', { name: 'Notiz (optional)' }), 'Erst nach dem Launch');
    await user.click(screen.getByRole('button', { name: 'Nein' }));

    await waitFor(() => expect(onSettled).toHaveBeenCalled());
    expect(sent('POST', '/api/v1/questions/q_1/answer')).toEqual([{ option_id: 'no', note: 'Erst nach dem Launch' }]);
    expect(currentToasts().at(-1)?.title).toBe('Antwort gesendet');
    // no withdraw for someone who did not ask
    expect(screen.queryByRole('button', { name: 'Zurückziehen' })).toBeNull();
  });

  it('hides a secret, sends it with Enter and shows a refusal of the server at its field', async () => {
    const user = userEvent.setup();
    const question = makeQuestion({ asked_by: null, options: [], input: { kind: 'secret', label: 'API-Schlüssel', variable: 'MAPS_KEY' } });
    let tries = 0;
    renderWith(<QuestionCard question={question} />, {
      'POST /api/v1/questions/q_1/answer': () =>
        ++tries === 1
          ? { status: 422, body: { type: 'about:blank', title: 'invalid', status: 422, reason: 'validation_failed', errors: { value: ['Zu lang.'] } } }
          : { body: { data: { ...question, state: 'answered' } } },
    });

    expect(await screen.findByRole('heading', { name: 'Rückfrage von werkbuch an Lene Vogt' })).toBeTruthy();
    const field = screen.getByLabelText('API-Schlüssel');
    expect(field.getAttribute('type')).toBe('password');
    expect(screen.getByText('Wird die Projekt-Variable MAPS_KEY; die Rückfrage behält den Wert nicht.')).toBeTruthy();
    // nothing typed: "Senden" says why
    expect(screen.getByRole('button', { name: 'Senden' }).getAttribute('aria-disabled')).toBe('true');
    await user.type(field, 's3cret{Enter}');

    expect(await screen.findByText('Zu lang.')).toBeTruthy();
    await user.type(field, '{Enter}');
    await waitFor(() => expect(currentToasts().at(-1)?.title).toBe('Antwort gesendet'));
    expect(sent('POST', '/api/v1/questions/q_1/answer')).toEqual([
      { value: 's3cret', note: null },
      { value: 's3cret', note: null },
    ]);
  });

  it('answers in several lines and says a refusal without a field as a notice', async () => {
    const user = userEvent.setup();
    const question = makeQuestion({ input: { kind: 'textarea', label: 'Anderes' } });
    renderWith(<QuestionCard question={question} />, {
      'POST /api/v1/questions/q_1/answer': () => ({ status: 409, body: { type: 'about:blank', title: 'not open', status: 409, reason: 'question_not_open', detail: 'Diese Rückfrage ist nicht mehr offen.' } }),
    });

    await user.type(await screen.findByRole('textbox', { name: 'Anderes' }), 'Lieber unten');
    await user.click(screen.getByRole('button', { name: 'Senden' }));

    expect((await screen.findByRole('alert')).textContent).toContain('Diese Rückfrage ist nicht mehr offen.');
    expect(sent('POST', '/api/v1/questions/q_1/answer')).toEqual([{ value: 'Lieber unten', note: null }]);
  });

  it('says why someone may not answer, and lets the asker withdraw it', async () => {
    const user = userEvent.setup();
    signedIn = ida;
    const question = makeQuestion({ answer_refusal: 'question_addressee_only' });
    let tries = 0;
    renderWith(<QuestionCard question={question} />, {
      'POST /api/v1/questions/q_1/withdraw': () =>
        ++tries === 1 ? { status: 500, body: { type: 'about:blank', title: 'oops', status: 500, reason: 'server_error' } } : { body: { data: { ...question, state: 'withdrawn' } } },
    });

    expect(await screen.findByText('Du kannst diese Rückfrage nicht beantworten')).toBeTruthy();
    expect(screen.getByText('Nur die gefragte Person oder ein Org-Admin darf diese Rückfrage beantworten.')).toBeTruthy();
    expect(screen.queryByRole('button', { name: 'Ja' })).toBeNull();
    await user.click(screen.getByRole('button', { name: 'Zurückziehen' }));
    await waitFor(() => expect(currentToasts().at(-1)?.title).toBe('Rückfrage nicht zurückgezogen'));
    await user.click(screen.getByRole('button', { name: 'Zurückziehen' }));
    await waitFor(() => expect(currentToasts().at(-1)?.title).toBe('Rückfrage zurückgezogen'));
  });

  it('says at an option with an action why the reader may not pick it, and sends the others', async () => {
    const user = userEvent.setup();
    const question = makeQuestion({
      options: [
        { id: 'close', label: 'Schließen', action: 'close', refusal: 'question_action_forbidden' },
        { id: 'mine', label: 'Übernehme ich' },
      ],
    });
    renderWith(<QuestionCard question={question} />, { 'POST /api/v1/questions/q_1/answer': answered(question, { option_id: 'mine' }) });

    const blocked = await screen.findByRole('button', { name: 'Schließen' });
    expect(blocked.getAttribute('aria-disabled')).toBe('true');
    expect(document.getElementById(blocked.getAttribute('aria-describedby') ?? '')?.textContent).toBe(
      'Diese Option ändert das Item: wählen darf sie nur, wer das Item ändern darf.',
    );
    await user.click(blocked);
    await user.click(screen.getByRole('button', { name: 'Übernehme ich' }));
    await waitFor(() => expect(sent('POST', '/api/v1/questions/q_1/answer')).toEqual([{ option_id: 'mine', note: null }]));
  });

  it('says at an input that releases why the reader may not send it, even with a tag typed', async () => {
    const user = userEvent.setup();
    const question = makeQuestion({
      options: [{ id: 'release', label: 'Release v1.3.0', action: 'release', tag: 'v1.3.0', refusal: 'question_release_forbidden' }],
      input: { kind: 'text', label: 'Andere Version', action: 'release', refusal: 'question_release_forbidden' },
    });
    renderWith(<QuestionCard question={question} />);

    await user.type(await screen.findByLabelText('Andere Version'), 'v1.4.0');
    const send = screen.getByRole('button', { name: 'Senden' });
    expect(send.getAttribute('aria-disabled')).toBe('true');
    expect(document.getElementById(send.getAttribute('aria-describedby') ?? '')?.textContent).toBe(
      'Diese Option setzt einen Release-Tag: wählen darf sie nur eine Person, die die Agenten des Projekts einrichten darf.',
    );
  });

  it('shows what an approval of a skill proposal switches on and the text of its version, and locks it for whom it is not', async () => {
    const user = userEvent.setup();
    const skill = { proposal_id: 'sp_1', refusal: 'question_skill_forbidden' } as const;
    const question = makeQuestion({
      options: [
        { id: 'mine', label: 'Freigeben in meiner Fassung', action: 'approve_skill', ...skill, project_ids: ['p_web', 'p_app'], projects: ['WEB', 'APP'], description: 'Vor einem Composer-Update.', body: '1. `composer audit`\n2. Tests' },
        { id: 'asis', label: 'Freigeben wie vorgeschlagen', action: 'approve_skill', ...skill },
        { id: 'short', label: 'Freigeben mit neuer Beschreibung', action: 'approve_skill', ...skill, projects: ['WEB'], description: 'Nur vor Sicherheitsupdates.' },
        { id: 'no', label: 'Ablehnen', action: 'reject_skill', ...skill, reason: 'Doppelt.' },
      ],
    });
    renderWith(<QuestionCard question={question} />);

    const skills = within(await screen.findByRole('list'));
    expect(skills.getAllByRole('listitem').map((item) => item.firstChild?.textContent + (item.children[1]?.textContent ?? ''))).toEqual([
      'Freigeben in meiner Fassung · Schaltet ein in: WEB, APP',
      'Freigeben wie vorgeschlagen · Schaltet ein wie vorgeschlagen (neuer Skill: das Projekt des Auftrags)',
      'Freigeben mit neuer Beschreibung · Schaltet ein in: WEB',
    ]);
    const version = skills.getAllByText('Text dieser Fassung')[0];
    await user.click(version);
    expect(version.closest('details')?.open).toBe(true);
    expect(skills.getByText('Vor einem Composer-Update.')).toBeTruthy();
    expect(skills.getByText(/composer audit/).textContent).toBe('1. `composer audit`\n2. Tests');
    // a version with a new description alone shows it, without an empty text
    const short = skills.getAllByRole('listitem')[2];
    expect(within(short).getByText('Nur vor Sicherheitsupdates.')).toBeTruthy();
    expect(short.querySelector('pre')).toBeNull();
    expect(screen.getByRole('button', { name: 'Ablehnen' }).getAttribute('aria-disabled')).toBe('true');
  });

  it('reads an unknown refusal and an unknown person as they are', async () => {
    renderWith(<QuestionCard question={makeQuestion({ asked_by: 'u_gone', addressee_id: 'u_gone', answer_refusal: 'something_new' })} />);
    expect(await screen.findByText('something_new')).toBeTruthy();
    expect(screen.getByRole('heading').textContent).toBe('Rückfrage von Unbekannt an Unbekannt');
  });
});

describe('AskQuestionDialog', () => {
  const item = { id: 'wi_web_48', key: 'WEB-48', project_id: 'p_web' };

  it('asks a person of the project with buttons, one per line', async () => {
    const user = userEvent.setup();
    const onOpenChange = vi.fn();
    renderWith(<AskQuestionDialog item={item} open onOpenChange={onOpenChange} />, {
      'POST /api/v1/work-items/wi_web_48/questions': () => ({ status: 201, body: { data: makeQuestion() } }),
    });

    expect(await screen.findByRole('dialog', { name: 'Rückfrage an WEB-48 stellen' })).toBeTruthy();
    await user.click(screen.getByRole('combobox', { name: /Wen fragen/ }));
    await user.click(await screen.findByRole('option', { name: 'Lene Vogt' }));
    await user.type(screen.getByRole('textbox', { name: 'Lage' }), 'Newsletter auf die Startseite?');
    await user.type(screen.getByRole('textbox', { name: 'Hintergrund (optional)' }), 'Siehe **Brief**');
    await user.type(screen.getByRole('textbox', { name: 'Buttons (optional)' }), 'Ja{Enter}{Enter} Nein ');
    await user.click(screen.getByRole('button', { name: 'Fragen' }));

    await waitFor(() => expect(onOpenChange).toHaveBeenCalledWith(false));
    expect(sent('POST', '/api/v1/work-items/wi_web_48/questions')).toEqual([
      {
        addressee_id: 'u_lene',
        summary: 'Newsletter auf die Startseite?',
        background: 'Siehe **Brief**',
        options: [
          { id: 'o1', label: 'Ja' },
          { id: 'o2', label: 'Nein' },
        ],
        input: null,
      },
    ]);
    expect(currentToasts().at(-1)?.title).toBe('Rückfrage an WEB-48 gestellt');
  });

  it('asks for a secret without buttons and shows the refusals of the server at their fields', async () => {
    const user = userEvent.setup();
    renderWith(<AskQuestionDialog item={item} open onOpenChange={() => {}} />, {
      'POST /api/v1/work-items/wi_web_48/questions': () => ({
        status: 422,
        body: {
          type: 'about:blank',
          title: 'invalid',
          status: 422,
          reason: 'validation_failed',
          errors: { addressee_id: ['Wen?'], 'input.variable': ['Kein Name.'], 'options.1.label': ['Zu lang.'], other: ['Sonst etwas.'] },
        },
      }),
    });

    await user.type(await screen.findByRole('textbox', { name: 'Buttons (optional)' }), 'Ja');
    await user.click(screen.getByRole('combobox', { name: /Eingabe/ }));
    await user.click(await screen.findByRole('option', { name: 'Geheimnis' }));
    // a secret takes no buttons
    expect((screen.getByRole('textbox', { name: 'Buttons (optional)' }) as HTMLTextAreaElement).disabled).toBe(true);
    await user.type(screen.getByRole('textbox', { name: 'Beschriftung der Eingabe' }), 'Schlüssel');
    await user.type(screen.getByRole('textbox', { name: 'Projekt-Variable' }), 'MAPS_KEY');
    await user.click(screen.getByRole('button', { name: 'Fragen' }));

    expect(await screen.findByText('Wen?')).toBeTruthy();
    expect(screen.getByText('Kein Name.')).toBeTruthy();
    expect(screen.getByText('Zu lang.')).toBeTruthy();
    expect(screen.getByText('Sonst etwas.')).toBeTruthy();
    expect(sent('POST', '/api/v1/work-items/wi_web_48/questions')).toEqual([
      { addressee_id: '', summary: '', background: null, options: [], input: { kind: 'secret', label: 'Schlüssel', variable: 'MAPS_KEY' } },
    ]);
  });

  it('opens from askQuestionAt in the dialog host', async () => {
    renderWith(<ItemDialogsHost />);
    askQuestionAt(item);
    expect(await screen.findByRole('dialog', { name: 'Rückfrage an WEB-48 stellen' })).toBeTruthy();
  });
});
