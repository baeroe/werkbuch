import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter } from 'react-router';
import { RouterProvider } from 'react-router/dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { getDb, saveDb } from '@/api/db';
import { createWorkItem, getWorkItem, listWorkItems } from '@/api/workItems';
import { currentToasts, resetToasts } from '@/components/ui/toast';
import { TooltipProvider } from '@/components/ui/Tooltip';
import { CommandPalette } from '@/features/palette/CommandPalette';
import { listCommands } from '@/lib/commands';
import { useUiStore } from '@/store/ui';
import { asUser, resetApi } from '@/test/api';
import ItemsRoute from '../routes';

function renderAt(path: string, { palette = false } = {}) {
  const router = createMemoryRouter(
    [
      {
        path: '/projects/:identifier',
        element: (
          <>
            <ItemsRoute preset="project" />
            {palette && <CommandPalette />}
          </>
        ),
      },
      { path: '/views/:viewId', element: <ItemsRoute preset="view" /> },
    ],
    { initialEntries: [path] },
  );
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <QueryClientProvider client={client}>
      <TooltipProvider>
        <RouterProvider router={router} />
      </TooltipProvider>
    </QueryClientProvider>,
  );
  return router;
}

const column = (name: string) => screen.getByRole('region', { name });
const cardIn = (columnName: string, key: string) => within(column(columnName)).getByRole('article', { name: new RegExp(`^${key} `) });
/** A key on the focused element, as the shortcut registry hears it. */
const press = (key: string, init: KeyboardEventInit = {}) => act(() => void fireEvent.keyDown(document.activeElement ?? document.body, { key, ...init }));
const lastToast = () => currentToasts().at(-1);

beforeEach(() => {
  resetApi();
  useUiStore.setState(useUiStore.getInitialState());
  resetToasts();
  window.scrollTo = vi.fn();
});

describe('the board', () => {
  it('shows a column for every status of the workflow, empty ones included, with the cards in them', async () => {
    const router = renderAt('/projects/APP?layout=board');
    expect(await screen.findByRole('region', { name: 'Kundenfreigabe' })).toBeTruthy();
    for (const name of ['Backlog', 'Todo', 'In Progress', 'Review', 'Done', 'Cancelled']) expect(column(name)).toBeTruthy();
    expect(cardIn('Todo', 'APP-16')).toBeTruthy();
    expect(cardIn('Kundenfreigabe', 'APP-15')).toBeTruthy();
    router.dispose();
  });

  it('moves the card under the cursor to the next allowed column with ⇧→ and keeps the focus on it', async () => {
    const router = renderAt('/projects/APP?layout=board');
    await screen.findByRole('region', { name: 'Todo' });
    act(() => cardIn('Todo', 'APP-16').focus());

    press('ArrowRight', { shiftKey: true });
    await waitFor(async () => expect((await getWorkItem('APP-16')).item.state_id).toBe('app_progress'));
    await waitFor(() => expect(document.activeElement).toBe(cardIn('In Progress', 'APP-16')));
    router.dispose();
  });

  it('refuses ⇧← where the workflow allows no move and names the transition in a toast', async () => {
    const router = renderAt('/projects/APP?layout=board');
    await screen.findByRole('region', { name: 'Todo' });
    act(() => cardIn('Todo', 'APP-16').focus());

    press('ArrowLeft', { shiftKey: true });
    expect(lastToast()).toMatchObject({ tone: 'error', description: 'Von „Todo“ nach „Backlog“ ist im Workflow „Agentur-Freigabe“ nicht erlaubt.' });
    expect((await getWorkItem('APP-16')).item.state_id).toBe('app_todo');
    expect(cardIn('Todo', 'APP-16')).toBe(document.activeElement);
    router.dispose();
  });

  it('asks for the resolution before a card moves into Done', async () => {
    const user = userEvent.setup();
    const router = renderAt('/projects/APP?layout=board');
    await screen.findByRole('region', { name: 'Kundenfreigabe' });
    act(() => cardIn('Kundenfreigabe', 'APP-15').focus());

    press('ArrowRight', { shiftKey: true });
    const dialog = await screen.findByRole('dialog', { name: 'APP-15 auf Done setzen' });
    await waitFor(() => expect(document.activeElement).toBe(within(dialog).getByRole('radio', { name: 'Done' })));
    await user.keyboard('{Enter}');

    await waitFor(async () => expect((await getWorkItem('APP-15')).item).toMatchObject({ state_id: 'app_done', resolution_id: 'res_done' }));
    router.dispose();
  });

  it('moves the cursor down a column with ↓, stops at its end, and goes into the next column with →', async () => {
    const router = renderAt('/projects/APP?layout=board');
    await screen.findByRole('region', { name: 'Todo' });
    const todo = within(column('Todo')).getAllByRole('article');
    expect(todo.length).toBeGreaterThan(1);
    act(() => todo[0].focus());

    press('ArrowDown');
    expect(document.activeElement).toBe(todo[1]);
    // at the end of a column ↓ and j stay there; in the order of the whole list they would go on to the next column
    act(() => todo.at(-1)!.focus());
    press('ArrowDown');
    expect(document.activeElement).toBe(todo.at(-1));
    press('j');
    expect(document.activeElement).toBe(todo.at(-1));
    press('ArrowRight');
    expect(column('In Progress').contains(document.activeElement)).toBe(true);
    // one card is the tab stop
    expect(document.querySelectorAll('[data-nav-target][tabindex="0"]')).toHaveLength(1);
    router.dispose();
  });

  it('says why at the edge of the board when ⇧← finds no column', async () => {
    const router = renderAt('/projects/APP?layout=board');
    await screen.findByRole('region', { name: 'Backlog' });
    act(() => cardIn('Backlog', 'APP-13').focus());

    press('ArrowLeft', { shiftKey: true });
    expect(lastToast()).toMatchObject({ tone: 'error', description: '„Backlog“ ist die erste Spalte.' });
    router.dispose();
  });

  it('moves the cursor card down its column from the palette, a way without dragging (WCAG 2.5.7)', async () => {
    const router = renderAt('/projects/WEB?layout=board', { palette: true });
    await screen.findByRole('region', { name: 'Todo' });
    const todoOrder = async () =>
      (
        await listWorkItems({
          filter: { version: 1, conditions: [{ field: 'project', op: 'is', value: 'p_web' }, { field: 'state', op: 'is', value: 'std_todo' }] },
          sort: { field: 'rank', direction: 'asc' },
        })
      ).items.map((item) => item.key);
    expect((await todoOrder()).slice(0, 3)).toEqual(['WEB-43', 'WEB-44', 'WEB-48']);
    act(() => cardIn('Todo', 'WEB-43').focus());

    act(() => useUiStore.getState().setPaletteOpen(true));
    const input = await screen.findByRole('combobox', { name: 'Suchen oder Befehl eingeben' });
    fireEvent.change(input, { target: { value: 'Spalte nach unten' } });
    const command = await screen.findByRole('option', { name: /Karte in der Spalte nach unten/ });
    // the palette shows the shortcut beside the command
    expect(within(command).getByRole('img', { name: /Pfeil runter/ })).toBeTruthy();
    fireEvent.keyDown(input, { key: 'Enter' });

    await waitFor(async () => expect((await todoOrder()).slice(0, 3)).toEqual(['WEB-44', 'WEB-43', 'WEB-48']));
    router.dispose();
  });

  it('cancels a pointer drag with Escape and keeps the selection', async () => {
    const router = renderAt('/projects/WEB?layout=board');
    await screen.findByRole('region', { name: 'Todo' });
    act(() => useUiStore.getState().setSelection(['wi_web_44']));

    // the card's frame (li) holds the drag listeners: press, then move past the 5 px of the mouse sensor
    const frame = cardIn('Todo', 'WEB-48').parentElement!;
    act(() => void fireEvent.mouseDown(frame, { button: 0, clientX: 10, clientY: 10 }));
    act(() => void fireEvent.mouseMove(document, { clientX: 40, clientY: 40 }));
    expect(await screen.findByText('WEB-48 aufgenommen.')).toBeTruthy();

    act(() => void fireEvent.keyDown(document, { key: 'Escape', code: 'Escape' }));
    expect(await screen.findByText('Abgebrochen. WEB-48 liegt wieder an seinem Platz.')).toBeTruthy();
    expect(useUiStore.getState().selection).toEqual(['wi_web_44']);
    router.dispose();
  });

  it('creates an item in the status of the column with its quick add', async () => {
    const router = renderAt('/projects/APP?layout=board');
    fireEvent.click(await screen.findByRole('button', { name: 'Item in Todo anlegen' }));
    const input = screen.getByRole('textbox', { name: 'Neues Item in Todo' });
    fireEvent.change(input, { target: { value: 'Testflug planen' } });
    fireEvent.submit(input.closest('form')!);

    await waitFor(async () => {
      const page = await listWorkItems({ filter: { version: 1, conditions: [{ field: 'title', op: 'contains', value: 'Testflug' }] } });
      expect(page.items[0]).toMatchObject({ project_id: 'p_app', state_id: 'app_todo', type_id: 't_task' });
    });
    expect(await within(column('Todo')).findByRole('article', { name: /Testflug planen/ })).toBeTruthy();
    router.dispose();
  });

  it('creates a child of the epic with the quick add of its column, also when the default type is an epic', async () => {
    getDb().projects.find((project) => project.id === 'p_web')!.default_type_id = 't_epic';
    saveDb();
    const router = renderAt('/projects/WEB?layout=board&group=parent');
    fireEvent.click(await screen.findByRole('button', { name: 'Item in WEB-30 Relaunch Phase 1 anlegen' }));
    const input = screen.getByRole('textbox', { name: 'Neues Item in WEB-30 Relaunch Phase 1' });
    fireEvent.change(input, { target: { value: 'Pressebereich anlegen' } });
    fireEvent.submit(input.closest('form')!);

    await waitFor(async () => {
      const page = await listWorkItems({ filter: { version: 1, conditions: [{ field: 'title', op: 'contains', value: 'Pressebereich' }] } });
      expect(page.items[0]).toMatchObject({ project_id: 'p_web', parent_id: 'wi_web_30', type_id: 't_task' });
    });
    router.dispose();
  });

  it('keeps an empty quick add open, says what is missing and puts the focus on the title', async () => {
    const router = renderAt('/projects/APP?layout=board');
    fireEvent.click(await screen.findByRole('button', { name: 'Item in Todo anlegen' }));
    const input = screen.getByRole('textbox', { name: 'Neues Item in Todo' });
    const send = screen.getByRole('button', { name: 'Anlegen' });
    act(() => send.focus());
    fireEvent.click(send);

    expect(await screen.findByText('Gib einen Titel ein.')).toBeTruthy();
    expect(document.activeElement).toBe(input);
    router.dispose();
  });

  it('offers no quick add in a status a new item may not start in, and says why', async () => {
    const router = renderAt('/projects/APP?layout=board');
    const add = await screen.findByRole('button', { name: 'Item in Done anlegen' });
    expect(add.getAttribute('aria-disabled')).toBe('true');
    expect(document.getElementById(add.getAttribute('aria-describedby')!)?.textContent).toBe(
      'Neue Items starten in „Backlog“. Von dort nach „Done“ ist im Workflow „Agentur-Freigabe“ nicht erlaubt.',
    );
    router.dispose();
  });

  it('keeps the cards of a viewer in place and says why', async () => {
    asUser('u_theo');
    const router = renderAt('/projects/WEB?layout=board');
    await screen.findByRole('region', { name: 'Todo' });
    act(() => cardIn('Todo', 'WEB-48').focus());

    press('ArrowRight', { shiftKey: true });
    expect(lastToast()).toMatchObject({ tone: 'error', description: 'Im Projekt WEB darfst du nur lesen. Items ändern dürfen Member und Admins.' });
    expect((await getWorkItem('WEB-48')).item.state_id).toBe('std_todo');
    router.dispose();
  });
});

describe('the epic on the cards of child items', () => {
  /** What a card names before its key: its epic, in the row of its tab. */
  const epicOf = (card: HTMLElement) => card.querySelector<HTMLElement>('[data-parent-crumb]');

  it('a child card names its epic before its key, with key and title in its tooltip and in the name of the card', async () => {
    const router = renderAt('/projects/WEB?layout=board');
    await screen.findByRole('region', { name: 'In Progress' });
    const card = cardIn('In Progress', 'WEB-42');
    const epic = epicOf(card)!;
    expect(epic.textContent).toBe('Relaunch Phase 1');
    expect(epic.title).toBe('WEB-30 Relaunch Phase 1');
    // the epic, a chevron, then the tab with the key: the way the path of the item page reads
    expect(epic.querySelector('svg.lucide-chevron-right')).not.toBeNull();
    expect(epic.nextElementSibling?.textContent).toBe('WEB-42');
    expect(card.getAttribute('aria-label')).toBe('WEB-42 Startseite: Hero und Teaser bauen, Teil von WEB-30 Relaunch Phase 1');
    // nothing of its own to click: the card opens the preview
    expect(epic.querySelector('a, button')).toBeNull();
    expect(epic.closest('a, button')).toBeNull();
    router.dispose();
  });

  it('a click on the epic opens the preview, a click on the tab copies the key (WEBU-41)', async () => {
    const router = renderAt('/projects/WEB?layout=board');
    await screen.findByRole('region', { name: 'In Progress' });

    fireEvent.click(epicOf(cardIn('In Progress', 'WEB-42'))!);
    expect(useUiStore.getState().peekItemId).toBe('wi_web_42');

    act(() => useUiStore.getState().openPeek(null));
    const writeText = vi.fn(() => Promise.resolve());
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true });
    fireEvent.click(within(cardIn('In Progress', 'WEB-41')).getByRole('button', { name: 'WEB-41 kopieren' }));
    expect(writeText).toHaveBeenCalledWith('WEB-41');
    expect(useUiStore.getState().peekItemId).toBeNull();
    router.dispose();
  });

  it('an epic and an item without a parent name none', async () => {
    const router = renderAt('/projects/WEB?layout=board');
    await screen.findByRole('region', { name: 'In Progress' });
    for (const card of [cardIn('In Progress', 'WEB-30'), cardIn('Todo', 'WEB-44')]) {
      expect(epicOf(card)).toBeNull();
      expect(card.getAttribute('aria-label')).not.toContain('Teil von');
    }
    router.dispose();
  });

  it('a board grouped by parent names none: its columns are the epics', async () => {
    const router = renderAt('/projects/WEB?layout=board&group=parent');
    await screen.findByRole('region', { name: 'WEB-30 Relaunch Phase 1' });
    const card = cardIn('WEB-30 Relaunch Phase 1', 'WEB-42');
    expect(epicOf(card)).toBeNull();
    expect(card.getAttribute('aria-label')).toBe('WEB-42 Startseite: Hero und Teaser bauen');
    router.dispose();
  });

  it('names the right epic where the filter leaves the epic out (Typ = Task)', async () => {
    const filter = encodeURIComponent(JSON.stringify([{ field: 'type', op: 'is', value: 't_task' }]));
    const router = renderAt(`/projects/WEB?layout=board&filter=${filter}`);
    await screen.findByRole('region', { name: 'In Progress' });
    await waitFor(() => expect(within(column('In Progress')).queryByRole('article', { name: /^WEB-30 / })).toBeNull());
    expect(epicOf(cardIn('In Progress', 'WEB-42'))?.textContent).toBe('Relaunch Phase 1');
    expect(cardIn('In Progress', 'WEB-42').getAttribute('aria-label')).toContain('Teil von WEB-30 Relaunch Phase 1');
    router.dispose();
  });

  it('⇧P gives a card another epic, and the card names the new one', async () => {
    const phase2 = await createWorkItem({ project_id: 'p_web', type_id: 't_epic', title: 'Relaunch Phase 2' });
    const router = renderAt('/projects/WEB?layout=board', { palette: true });
    await screen.findByRole('region', { name: 'In Progress' });
    act(() => cardIn('In Progress', 'WEB-42').focus());
    await waitFor(() => expect(listCommands().find((entry) => entry.id === 'item.parent')?.when?.()).toBe(true));

    press('P', { shiftKey: true });
    const list = await screen.findByRole('listbox', { name: 'Eltern-Item setzen …' });
    fireEvent.click(within(list).getByRole('option', { name: /Relaunch Phase 2/ }));

    await waitFor(() => expect(epicOf(cardIn('In Progress', 'WEB-42'))?.textContent).toBe('Relaunch Phase 2'));
    expect(cardIn('In Progress', 'WEB-42').getAttribute('aria-label')).toBe(`WEB-42 Startseite: Hero und Teaser bauen, Teil von ${phase2.key} Relaunch Phase 2`);
    expect((await getWorkItem('WEB-42')).item.parent_id).toBe(phase2.id);
    router.dispose();
  });
});
