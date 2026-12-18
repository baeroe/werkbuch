import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Editor } from '@tiptap/react';
import { createRef, type ReactNode } from 'react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { currentToasts, resetToasts, runToastAction } from '@/components/ui/toast';
import { mockApi, type MockApi } from '@/test/api';
import { makeAttachment } from '@/test/fixtures';
import { FakeXhr, installFakeXhr, restoreFakeXhr } from '@/test/xhr';
import type { RichText } from '@/types';
import { newCompare, withoutHalfCompares } from './compare';
import { EditorEnvContext, type EditorEnv } from './EditorEnv';
import { preloadEditor, RichTextEditor } from './RichTextEditor';
import { RichTextView } from './RichTextView';
import { UploadContext, useUploadCounter, useUploadsPending } from './UploadContext';

// jsdom has no layout: ProseMirror measures the selection to scroll it into view
beforeAll(async () => {
  await preloadEditor();
  const empty = () => ({ x: 0, y: 0, top: 0, left: 0, right: 0, bottom: 0, width: 0, height: 0, toJSON: () => ({}) }) as DOMRect;
  Range.prototype.getBoundingClientRect = empty;
  Range.prototype.getClientRects = () => ({ length: 0, item: () => null, [Symbol.iterator]: [][Symbol.iterator] }) as unknown as DOMRectList;
  document.elementFromPoint = () => null;
});

let api: MockApi | null = null;
beforeEach(() => {
  installFakeXhr();
  resetToasts();
});
afterEach(() => {
  api?.restore();
  api = null;
  restoreFakeXhr();
  vi.restoreAllMocks();
});

const before = makeAttachment({ id: 'att_before', filename: 'vorher.png' });
const after = makeAttachment({ id: 'att_after', filename: 'nachher.png', preview_url: '/attachments/att_after/preview' });
const routes = {
  'GET /api/v1/attachments/att_before': () => ({ body: { data: before } }),
  'GET /api/v1/attachments/att_after': () => ({ body: { data: after } }),
};

const compare = (attrs: Record<string, string | null>): RichText => ({
  type: 'compare',
  attrs: { beforeAttachmentId: 'att_before', beforeAlt: 'Formular alt', afterAttachmentId: 'att_after', afterAlt: 'Formular neu', ...attrs },
});
const doc = (...content: RichText[]): RichText => ({ type: 'doc', content });
const paragraph = (text: string): RichText => ({ type: 'paragraph', content: [{ type: 'text', text }] });

function wrap(children: ReactNode, context: Partial<Pick<EditorEnv, 'onUploadError'>> = {}) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: 10_000 } } });
  return (
    <QueryClientProvider client={client}>
      <EditorEnvContext value={context}>{children}</EditorEnvContext>
    </QueryClientProvider>
  );
}

function Pending() {
  return <output aria-label="Uploads">{useUploadsPending()}</output>;
}

function Form({ children }: { children: ReactNode }) {
  const counter = useUploadCounter();
  return (
    <UploadContext value={counter}>
      {children}
      <Pending />
    </UploadContext>
  );
}

function renderEditor(value: RichText | null, { projectId = 'p_web' as string | null, context = {} as Partial<Pick<EditorEnv, 'onUploadError'>> } = {}) {
  api = mockApi(routes);
  const editorRef = createRef<Editor | null>();
  const onChange = vi.fn();
  const utils = render(
    wrap(
      <Form>
        <RichTextEditor value={value} onChange={onChange} preset="description" projectId={projectId ?? undefined} editorRef={editorRef} />
      </Form>,
      context,
    ),
  );
  return { ...utils, editorRef, onChange, lastDoc: () => onChange.mock.lastCall?.[0] as RichText | null };
}

/** The file inputs the editor opened, instead of the browser's file choice. */
function chosenInputs(): HTMLInputElement[] {
  const chosen: HTMLInputElement[] = [];
  vi.spyOn(HTMLInputElement.prototype, 'click').mockImplementation(function (this: HTMLInputElement) {
    chosen.push(this);
  });
  return chosen;
}

const choose = (input: HTMLInputElement, file: File) => {
  Object.defineProperty(input, 'files', { value: [file] });
  fireEvent.change(input);
};

const png = (name: string) => new File([new Uint8Array([137, 80, 78, 71])], name, { type: 'image/png' });

const answer = (attachment: ReturnType<typeof makeAttachment>) =>
  act(async () => {
    FakeXhr.last.answer(201, { data: attachment });
  });

describe('a compare block while reading', () => {
  const view = (value: RichText) => {
    api = mockApi(routes);
    return render(wrap(<RichTextView value={value} preset="comment" />));
  };

  it('shows both pictures under a divider that the arrows, Home and End move', async () => {
    const user = userEvent.setup();
    view(doc(compare({})));

    expect((await screen.findByRole('img', { name: 'Formular alt' })).getAttribute('src')).toBe('/attachments/att_before');
    expect((await screen.findByRole('img', { name: 'Formular neu' })).getAttribute('src')).toBe('/attachments/att_after/preview');
    const slider = screen.getByRole('slider', { name: 'Trennlinie zwischen Formular alt und Formular neu' });
    expect(slider.getAttribute('aria-valuenow')).toBe('50');
    expect(slider.getAttribute('aria-valuetext')).toBe('Trennlinie bei 50 %');

    slider.focus();
    await user.keyboard('{ArrowRight}{ArrowUp}');
    expect(slider.getAttribute('aria-valuenow')).toBe('60');
    await user.keyboard('{ArrowLeft}{ArrowDown}{ArrowDown}');
    expect(slider.getAttribute('aria-valuenow')).toBe('45');
    await user.keyboard('{End}{ArrowRight}');
    expect(slider.getAttribute('aria-valuenow')).toBe('100');
    expect(slider.style.left).toBe('100%');
    await user.keyboard('{Home}{ArrowLeft}');
    expect(slider.getAttribute('aria-valuenow')).toBe('0');
    // any other key is not the slider's
    await user.keyboard('a');
    expect(slider.getAttribute('aria-valuenow')).toBe('0');
  });

  it('puts the divider where the pointer presses and drags it', async () => {
    view(doc(compare({})));
    const slider = await screen.findByRole('slider');
    const stage = slider.parentElement!;
    stage.getBoundingClientRect = () => ({ left: 100, width: 200 }) as DOMRect;
    stage.setPointerCapture = vi.fn();
    let captured = false;
    stage.hasPointerCapture = () => captured;

    // another button than the main one does nothing
    fireEvent.pointerDown(stage, { button: 2, clientX: 150, pointerId: 1 });
    expect(slider.getAttribute('aria-valuenow')).toBe('50');
    fireEvent.pointerDown(stage, { button: 0, clientX: 150, pointerId: 1 });
    expect(slider.getAttribute('aria-valuenow')).toBe('25');
    expect(document.activeElement).toBe(slider);
    // a move without the pointer pressed changes nothing
    fireEvent.pointerMove(stage, { clientX: 250, pointerId: 1 });
    expect(slider.getAttribute('aria-valuenow')).toBe('25');
    captured = true;
    fireEvent.pointerMove(stage, { clientX: 250, pointerId: 1 });
    expect(slider.getAttribute('aria-valuenow')).toBe('75');
    // a stage without a width (not laid out) keeps the divider
    stage.getBoundingClientRect = () => ({ left: 0, width: 0 }) as DOMRect;
    fireEvent.pointerMove(stage, { clientX: 10, pointerId: 1 });
    expect(slider.getAttribute('aria-valuenow')).toBe('75');
  });

  it('toggles by click: one picture at a time, a click or Space shows the other', async () => {
    const user = userEvent.setup();
    view(doc(compare({ beforeAlt: null, afterAlt: '' })));

    const mode = await screen.findByRole('button', { name: 'Umschalten per Klick' });
    expect(mode.getAttribute('aria-pressed')).toBe('false');
    await user.click(mode);
    expect(mode.getAttribute('aria-pressed')).toBe('true');
    expect(screen.queryByRole('slider')).toBeNull();

    // without captions the sides are called „Vorher“ and „Nachher“
    const shown = screen.getByRole('button', { name: 'Vorher' });
    expect(shown.getAttribute('title')).toBe('„Nachher“ zeigen');
    await user.click(shown);
    expect(screen.getByRole('button', { name: 'Nachher' })).toBe(shown);
    shown.focus();
    await user.keyboard(' ');
    expect(screen.getByRole('button', { name: 'Vorher' })).toBe(shown);

    await user.click(mode);
    expect(screen.getByRole('slider', { name: 'Trennlinie zwischen Vorher und Nachher' })).toBeTruthy();
  });

  it('says when a picture loads, cannot be had or does not load', async () => {
    api = mockApi({ ...routes, 'GET /api/v1/attachments/att_after': () => ({ status: 404, body: { reason: 'not_found' } }) });
    render(wrap(<RichTextView value={doc(compare({}))} preset="comment" />));

    expect(screen.getByText('Formular alt: Bild wird geladen …')).toBeTruthy();
    expect(await screen.findByText('Formular neu: Bild nicht verfügbar')).toBeTruthy();
    fireEvent.error(await screen.findByRole('img', { name: 'Formular alt' }));
    expect(screen.getByText('Formular alt: Bild nicht verfügbar')).toBeTruthy();
  });

  it('reads the HTML of the server and writes it back', () => {
    const { editorRef } = renderEditor(null);
    act(() => {
      editorRef.current!.commands.setContent(
        '<div data-type="compare" data-before-attachment-id="att_before" data-before-alt="Alt" data-after-attachment-id="att_after"></div>',
      );
    });
    const [block] = editorRef.current!.getJSON().content!;
    expect(block).toEqual({ type: 'compare', attrs: { beforeAttachmentId: 'att_before', beforeAlt: 'Alt', afterAttachmentId: 'att_after', afterAlt: null } });
    expect(editorRef.current!.getHTML()).toContain('<div data-type="compare" data-before-attachment-id="att_before" data-before-alt="Alt" data-after-attachment-id="att_after"></div>');
  });
});

describe('a compare block in the editor', () => {
  it('keeps half a block when the form passes back what it saved without it (a save of the text around it)', async () => {
    api = mockApi(routes);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: 10_000 } } });
    const editorRef = createRef<Editor | null>();
    const onChange = vi.fn();
    const tree = (value: RichText | null) => (
      <QueryClientProvider client={client}>
        <RichTextEditor value={value} onChange={onChange} preset="description" projectId="p_web" editorRef={editorRef} />
      </QueryClientProvider>
    );
    const { rerender } = render(tree(doc(paragraph('Siehe:'))));
    act(() => {
      editorRef.current!.chain().focus('end').insertContent(newCompare()).run();
    });
    // a new block misses both pictures
    expect(await screen.findAllByText('Bild hierher ziehen')).toHaveLength(2);
    const reported = onChange.mock.lastCall![0] as RichText;
    expect((reported.content ?? []).some((node) => node.type === 'compare')).toBe(false);

    // the description saved what the editor reported and renders the stored text: a new object, without the block
    rerender(tree(structuredClone(reported)));
    expect(screen.getAllByText('Bild hierher ziehen')).toHaveLength(2);

    // a text that really changed still replaces it
    rerender(tree(doc(paragraph('Anders'))));
    expect(screen.queryByText('Bild hierher ziehen')).toBeNull();
    expect(screen.getByText('Anders')).toBeTruthy();
  });

  it('is inserted from the / menu with both captions and stays out of the text until both pictures are there', async () => {
    const user = userEvent.setup();
    const chosen = chosenInputs();
    const { lastDoc } = renderEditor(null);
    const compares = () => (lastDoc()?.content ?? []).filter((node) => node.type === 'compare');

    await user.click(screen.getByRole('textbox', { name: 'Beschreibung' }));
    await user.keyboard('Text{Enter}/vorher');
    const list = await screen.findByRole('listbox', { name: 'Blöcke' });
    expect(within(list).getAllByRole('option').map((option) => option.textContent)).toEqual(['Vorher/Nachher']);
    await user.keyboard('{Enter}');

    expect(screen.getByText('Der Block braucht beide Bilder, bis dahin wird er nicht gespeichert.')).toBeTruthy();
    expect((screen.getByRole('textbox', { name: 'Beschriftung vorher' }) as HTMLInputElement).value).toBe('Vorher');
    expect((screen.getByRole('textbox', { name: 'Beschriftung nachher' }) as HTMLInputElement).value).toBe('Nachher');
    expect(compares()).toEqual([]);

    await user.click(screen.getByRole('button', { name: 'Bild für „Vorher“ wählen' }));
    expect(chosen[0]).toMatchObject({ type: 'file', multiple: false, accept: 'image/png,image/jpeg,image/gif,image/webp,image/avif' });
    choose(chosen[0], png('vorher.png'));
    expect(screen.getByRole('progressbar', { name: 'Bild „Vorher“ wird hochgeladen …' }).getAttribute('aria-valuenow')).toBe('0');
    expect(screen.getByRole('status', { name: 'Uploads' }).textContent).toBe('1');
    act(() => FakeXhr.last.progress(30, 100));
    expect(screen.getByRole('progressbar').getAttribute('aria-valuenow')).toBe('30');
    await answer(before);
    expect(await screen.findByRole('img', { name: 'Vorher' })).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Bild für „Vorher“ ersetzen' })).toBeTruthy();
    // one picture is half a block: still not in the text
    expect(compares()).toEqual([]);

    await user.click(screen.getByRole('button', { name: 'Bild für „Nachher“ wählen' }));
    choose(chosen[1], png('nachher.png'));
    await answer(after);
    await waitFor(() =>
      expect(compares()).toEqual([{ type: 'compare', attrs: { beforeAttachmentId: 'att_before', beforeAlt: 'Vorher', afterAttachmentId: 'att_after', afterAlt: 'Nachher' } }]),
    );
    expect(screen.queryByText('Der Block braucht beide Bilder, bis dahin wird er nicht gespeichert.')).toBeNull();
    expect(screen.getByRole('status', { name: 'Uploads' }).textContent).toBe('0');

    // done: the block reads as it will, „Bearbeiten“ opens it again
    await user.click(screen.getByRole('button', { name: 'Fertig' }));
    expect(screen.getByRole('slider', { name: 'Trennlinie zwischen Vorher und Nachher' })).toBeTruthy();
    await user.click(screen.getByRole('button', { name: 'Bearbeiten' }));
    expect(screen.getByRole('textbox', { name: 'Beschriftung vorher' })).toBeTruthy();
  });

  it('changes a caption; an empty one is none', async () => {
    const user = userEvent.setup();
    const { lastDoc } = renderEditor(doc(compare({})));

    await user.click(await screen.findByRole('button', { name: 'Bearbeiten' }));
    const field = screen.getByRole('textbox', { name: 'Beschriftung nachher' });
    await user.clear(field);
    expect(lastDoc()!.content![0].attrs!.afterAlt).toBeNull();
    expect(field.getAttribute('placeholder')).toBe('Nachher');
    await user.type(field, 'Neu');
    expect(lastDoc()!.content![0].attrs!.afterAlt).toBe('Neu');
  });

  it('takes a picture dropped on a side, and refuses a file that is no picture', async () => {
    renderEditor(doc(compare({ afterAttachmentId: null })));
    const side = (await screen.findByText('Bild hierher ziehen')).closest<HTMLElement>('.rt-compare-side')!;

    const over = (types: string[]) => {
      const event = new Event('dragover', { bubbles: true, cancelable: true });
      Object.defineProperty(event, 'dataTransfer', { value: { types } });
      side.dispatchEvent(event);
      return event.defaultPrevented;
    };
    expect(over(['Files'])).toBe(true);
    expect(over(['text/plain'])).toBe(false);

    fireEvent.drop(side, { dataTransfer: { files: [] } });
    expect(FakeXhr.all).toHaveLength(0);
    fireEvent.drop(side, { dataTransfer: { files: [new File(['%PDF'], 'angebot.pdf', { type: 'application/pdf' })] } });
    expect(currentToasts().map((toast) => toast.title)).toEqual(['„angebot.pdf“ ist kein Bild.']);
    expect(FakeXhr.all).toHaveLength(0);

    fireEvent.drop(side, { dataTransfer: { files: [png('nachher.png')] } });
    await answer(after);
    expect(await screen.findByRole('img', { name: 'Formular neu' })).toBeTruthy();
  });

  it('says when an upload failed and tries again', async () => {
    renderEditor(doc(compare({ beforeAttachmentId: null })));
    const side = (await screen.findByText('Bild hierher ziehen')).closest<HTMLElement>('.rt-compare-side')!;

    fireEvent.drop(side, { dataTransfer: { files: [png('vorher.png')] } });
    await act(async () => FakeXhr.last.answer(503, { title: 'Nicht erreichbar' }));
    expect(currentToasts().map((toast) => toast.title)).toEqual(['„vorher.png“ nicht hochgeladen']);
    expect(screen.getByText('Bild hierher ziehen')).toBeTruthy();

    act(() => runToastAction(currentToasts()[0].id));
    expect(FakeXhr.all).toHaveLength(2);
    await answer(before);
    expect(await screen.findByRole('img', { name: 'Formular alt' })).toBeTruthy();
  });

  it('hands a failed upload to the form when it listens', async () => {
    const onUploadError = vi.fn();
    renderEditor(doc(compare({ beforeAttachmentId: null })), { context: { onUploadError } });
    const side = (await screen.findByText('Bild hierher ziehen')).closest<HTMLElement>('.rt-compare-side')!;
    const file = png('vorher.png');

    fireEvent.drop(side, { dataTransfer: { files: [file] } });
    await act(async () => FakeXhr.last.answer(413, { title: 'Zu groß' }));
    expect(onUploadError).toHaveBeenCalledWith(file, expect.anything());
    expect(currentToasts()).toEqual([]);
  });

  it('uploads nothing without a project', async () => {
    renderEditor(doc(compare({ beforeAttachmentId: null })), { projectId: null });
    const side = (await screen.findByText('Bild hierher ziehen')).closest<HTMLElement>('.rt-compare-side')!;

    fireEvent.drop(side, { dataTransfer: { files: [png('vorher.png')] } });
    expect(FakeXhr.all).toHaveLength(0);
    expect(currentToasts().map((toast) => toast.title)).toEqual(['Hier lassen sich keine Dateien hochladen: Der Text gehört zu keinem Projekt.']);
  });

  it('puts an upload into no text once its editor went away', async () => {
    const { unmount } = renderEditor(doc(compare({ beforeAttachmentId: null })));
    const side = (await screen.findByText('Bild hierher ziehen')).closest<HTMLElement>('.rt-compare-side')!;

    fireEvent.drop(side, { dataTransfer: { files: [png('vorher.png')] } });
    const xhr = FakeXhr.last;
    unmount();
    expect(xhr.abort).toHaveBeenCalled();
    // the toast of the stopped upload, no failure
    expect(currentToasts().map((toast) => toast.title)).toEqual(['Upload abgebrochen: vorher.png']);
  });
});

describe('withoutHalfCompares', () => {
  it('leaves out every block that misses a picture, also inside other blocks', () => {
    const whole = compare({});
    const quote: RichText = { type: 'blockquote', content: [compare({ afterAttachmentId: null }), paragraph('Zitat')] };
    expect(withoutHalfCompares(doc(whole, newCompare(), quote))).toEqual(doc(whole, { type: 'blockquote', content: [paragraph('Zitat')] }));
  });

  it('gives a quote or a cell whose only block was half a compare an empty paragraph, as the server needs one', () => {
    const quote: RichText = { type: 'blockquote', content: [newCompare()] };
    const cell: RichText = { type: 'tableCell', content: [newCompare()] };
    const table: RichText = { type: 'table', content: [{ type: 'tableRow', content: [cell] }] };
    expect(withoutHalfCompares(doc(quote, table))).toEqual(
      doc({ type: 'blockquote', content: [{ type: 'paragraph' }] }, { type: 'table', content: [{ type: 'tableRow', content: [{ type: 'tableCell', content: [{ type: 'paragraph' }] }] }] }),
    );
  });

  it('reports a quote whose empty line became half a block with a line again (the block replaced it)', () => {
    const { editorRef, lastDoc } = renderEditor(doc({ type: 'blockquote', content: [{ type: 'paragraph' }] }));
    act(() => {
      editorRef.current!.chain().focus('start').insertContent(newCompare()).run();
    });
    expect(editorRef.current!.getJSON().content![0].content!.map((node) => node.type)).toEqual(['compare']);
    expect(lastDoc()!.content![0]).toEqual({ type: 'blockquote', content: [{ type: 'paragraph' }] });
  });
});
