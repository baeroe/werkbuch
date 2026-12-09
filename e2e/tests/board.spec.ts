import type { Locator, Page } from '@playwright/test';
import { expect, test } from '../fixtures';
import { allEntries, api, arrowTo, createE2eProject, createE2eView, createItem, isPhone, removeE2eProject, removeE2eView, runId, tabTo, tr, variant } from '../helpers';

// The board of a project with the agency workflow (Agentur-Freigabe: Backlog → Todo → In Progress → Review →
// Kundenfreigabe → Done), signed in as the e2e person (playwright.config.ts), in English. Each test works in a project
// of its own (`E2E …`, removed after it) with one or two items over the API. Moves and the quick add go with the
// keyboard only; the drags with the mouse, on a screen wide enough for every column up to Done.

const name = (what: string) => `E2E board ${what} ${variant()} ${runId()}`;

/** A project with the agency workflow and items in Todo: "Login form", then the `more` titles; `extra` goes into each. */
async function boardProject(page: Page, what: string, more: string[] = [], extra: Record<string, unknown> = {}): Promise<{ id: string; identifier: string; key: string; keys: string[] }> {
  const workflow = (await allEntries(page, 'workflows')).find((entry) => entry.name === 'Agentur-Freigabe') as { states: { id: string; name: string }[] };
  const project = await createE2eProject(page, name(what), { workflow: 'Agentur-Freigabe', types: ['Task'] });
  const todo = workflow.states.find((state) => state.name === 'Todo')!.id;
  const keys: string[] = [];
  for (const title of ['Login form', ...more]) keys.push((await createItem(page, { project_id: project.id, title, state_id: todo, ...extra })).key);
  return { id: project.id, identifier: project.identifier, key: keys[0]!, keys };
}

const column = (page: Page, state: string) => page.getByRole('region', { name: state, exact: true });
const card = (page: Page, state: string, key: string) => column(page, state).getByRole('article', { name: new RegExp(`^${key} `) });

/** Opens the board of the project and puts the focus on the card in Todo, its tab stop. */
async function openBoard(page: Page, identifier: string, key: string) {
  await page.goto(`/projects/${identifier}?layout=board`);
  await expect(card(page, 'Todo', key)).toBeVisible();
  await tabTo(page, card(page, 'Todo', key), { max: 80 });
}

test('moves a card with shift+arrow to the next allowed column', async ({ page }) => {
  await page.goto('/my-items');
  const { identifier, key } = await boardProject(page, 'move');
  try {
    await openBoard(page, identifier, key);
    await page.keyboard.press('Shift+ArrowRight');
    // the card stands in its new column at once and keeps the focus; a status line says it
    await expect(card(page, 'In Progress', key)).toBeFocused();
    await expect(card(page, 'Todo', key)).toHaveCount(0);
    await expect(page.getByRole('status', { name: tr('en', 'items.board.announcements') })).toHaveText(
      tr('en', 'items.board.moved.state', { key, state: 'In Progress' }),
    );

    // the server has it
    await page.reload();
    await expect(card(page, 'In Progress', key)).toBeVisible();
  } finally {
    await removeE2eProject(page, identifier);
  }
});

test('keeps the preview on its item when a status from the preview takes the card off a filtered board (WEBU-80)', async ({ page }) => {
  await page.goto('/my-items');
  const { identifier, key } = await boardProject(page, 'preview', ['Signup form']);
  try {
    const todoOnly = encodeURIComponent(JSON.stringify([{ field: 'state_category', op: 'in', value: ['unstarted'] }]));
    await page.goto(`/projects/${identifier}?layout=board&filter=${todoOnly}`);
    await expect(card(page, 'Todo', key)).toBeVisible();
    await tabTo(page, card(page, 'Todo', key), { max: 80 });
    await page.keyboard.press(' ');
    const preview = page.getByRole('dialog', { name: tr('en', 'items.peek.label') });
    await expect(preview.getByRole('heading', { name: 'Login form' })).toBeVisible();

    // s in the preview: In Progress leaves the filter, the card leaves the board, the preview stays with its item
    await page.keyboard.press('s');
    const palette = page.getByRole('dialog', { name: tr('en', 'palette.title') });
    await expect(palette.getByRole('combobox', { name: tr('en', 'shortcuts.item.state') })).toBeFocused();
    await page.keyboard.type('In Progress');
    await expect(palette.getByRole('option', { name: /^In Progress/ })).toBeVisible();
    await page.keyboard.press('Enter');
    await expect(palette).toBeHidden();

    await expect(card(page, 'Todo', key)).toHaveCount(0);
    await expect(card(page, 'Todo', `${identifier}-2`)).toBeVisible();
    await expect(preview.getByRole('heading', { name: 'Login form' })).toBeVisible();
    await expect(preview.getByRole('combobox', { name: new RegExp(`^${tr('en', 'items.fields.picker.name', { label: tr('en', 'items.fields.state.label'), value: 'In Progress' })}`) })).toBeVisible();
  } finally {
    await page.goto('/my-items');
    await removeE2eProject(page, identifier);
  }
});

test('hides the empty columns from the display menu with the keyboard (WEBU-79)', async ({ page }) => {
  await page.goto('/my-items');
  const { identifier, key } = await boardProject(page, 'hide empty');
  try {
    await openBoard(page, identifier, key);
    await expect(column(page, 'Review')).toBeVisible();
    await tabTo(page, page.getByRole('button', { name: tr('en', 'items.display.label'), exact: true }), { max: 80, backwards: true });
    await page.keyboard.press('Enter');
    const menu = page.getByRole('dialog', { name: tr('en', 'items.display.label') });
    await tabTo(page, menu.getByRole('switch', { name: tr('en', 'items.display.hide_empty') }));
    await page.keyboard.press(' ');
    await page.keyboard.press('Escape');
    await expect(menu).toBeHidden();

    // only Todo holds a card: the other six go, the status line says it
    await expect(column(page, 'Review')).toHaveCount(0);
    await expect(card(page, 'Todo', key)).toBeVisible();
    await expect(page.getByRole('status', { name: tr('en', 'items.board.announcements') })).toContainText(tr('en', 'items.board.hidden.other', { count: '6' }));

    // the project remembers its display (WEBU-92): not in the address, still on after leaving and coming back
    await expect(page).not.toHaveURL(/[?&]empty=/);
    await page.goto('/my-items');
    await page.goto(`/projects/${identifier}?layout=board`);
    await expect(card(page, 'Todo', key)).toBeVisible();
    await expect(column(page, 'Review')).toHaveCount(0);
  } finally {
    await removeE2eProject(page, identifier);
  }
});

/** A board project whose "Login form" blocks "Signup form", both in Todo: the keys of both. */
async function blockedProject(page: Page, what: string): Promise<{ identifier: string; blocker: string; held: string }> {
  const { identifier, keys } = await boardProject(page, what, ['Signup form']);
  const blocks = (await allEntries(page, 'relation-types')).find((entry) => entry.built_in === 'blocks') as { id: string };
  expect((await api(page, 'POST', `/api/v1/work-items/${keys[0]}/relations`, { type_id: blocks.id, target_id: keys[1] })).status()).toBe(201);
  return { identifier, blocker: keys[0]!, held: keys[1]! };
}

test('hides the blocked cards from the display menu with the keyboard (WEBU-196)', async ({ page }) => {
  await page.goto('/my-items');
  const { identifier, blocker, held } = await blockedProject(page, 'hide blocked');
  try {
    await openBoard(page, identifier, blocker);
    await expect(card(page, 'Todo', held)).toBeVisible();
    await tabTo(page, page.getByRole('button', { name: tr('en', 'items.display.label'), exact: true }), { max: 80, backwards: true });
    await page.keyboard.press('Enter');
    const menu = page.getByRole('dialog', { name: tr('en', 'items.display.label') });
    await tabTo(page, menu.getByRole('switch', { name: tr('en', 'items.display.hide_blocked') }));
    await page.keyboard.press(' ');
    await page.keyboard.press('Escape');
    await expect(menu).toBeHidden();

    // the blocker stays, the card it holds up goes
    await expect(card(page, 'Todo', held)).toHaveCount(0);
    await expect(card(page, 'Todo', blocker)).toBeVisible();
  } finally {
    await removeE2eProject(page, identifier);
  }
});

const hideButton = (page: Page, state: string) => column(page, state).getByRole('button', { name: tr('en', 'items.board.hide_column', { column: state }) });
const hiddenArea = (page: Page) => page.getByRole('region', { name: tr('en', 'items.board.hidden_columns'), exact: true });
const showButton = (page: Page, state: string) => hiddenArea(page).getByRole('button', { name: new RegExp(`^${state}, `) });

test('hides a column of Meine Items with the keyboard, keeps it after a reload and shows it again (WEBU-140)', async ({ page }) => {
  await page.goto('/my-items');
  const me = (await (await api(page, 'GET', '/api/v1/me')).json()) as { data: { id: string } };
  const { identifier } = await boardProject(page, 'hide mine', [], { assignee_id: me.data.id });
  try {
    await page.goto('/my-items?layout=board');
    await expect(column(page, 'Backlog')).toBeVisible();
    await expect(hiddenArea(page)).toHaveCount(0);

    await tabTo(page, hideButton(page, 'Backlog'), { max: 80 });
    await page.keyboard.press('Enter');
    await expect(column(page, 'Backlog')).toHaveCount(0);
    // the focus went to the next column, not to the page
    await expect(hideButton(page, 'Unstarted')).toBeFocused();
    await expect(showButton(page, 'Backlog')).toBeVisible();

    // Meine Items remembers it (WEBU-92), not in the address
    await expect(page).not.toHaveURL(/[?&]hidden=/);
    await page.reload();
    await expect(column(page, 'Unstarted')).toBeVisible();
    await expect(column(page, 'Backlog')).toHaveCount(0);

    await tabTo(page, showButton(page, 'Backlog'), { max: 120 });
    await page.keyboard.press('Enter');
    await expect(column(page, 'Backlog')).toBeVisible();
    await expect(hideButton(page, 'Backlog')).toBeFocused();
    await expect(hiddenArea(page)).toHaveCount(0);
  } finally {
    await removeE2eProject(page, identifier);
  }
});

test('hides a column of a view, saves it, and shows every column of another grouping (WEBU-140)', async ({ page }) => {
  await page.goto('/my-items');
  const { id, identifier, key } = await boardProject(page, 'hide column');
  const view = await createE2eView(page, {
    name: 'hidden columns',
    filter: { version: 1, conditions: [{ field: 'project', op: 'is', value: id }] },
    display: { group_by: 'state', sort: { field: 'rank', direction: 'asc' }, fields: ['key', 'state'], show_sub_items: true },
  });
  try {
    await page.goto(`/views/${view.id}?layout=board`);
    await expect(card(page, 'Todo', key)).toBeVisible();
    await tabTo(page, hideButton(page, 'Backlog'), { max: 80 });
    await page.keyboard.press('Enter');
    await expect(column(page, 'Backlog')).toHaveCount(0);
    // a view keeps it in the address until it is saved
    await expect(page).toHaveURL(/[?&]hidden=/);
    await tabTo(page, page.getByRole('button', { name: tr('en', 'items.save.save'), exact: true }), { max: 80, backwards: true });
    await page.keyboard.press('Enter');
    await expect(page.getByText(tr('en', 'items.save.unsaved'), { exact: true })).toBeHidden();
    await expect(page).not.toHaveURL(/[?&]hidden=/);

    await page.reload();
    await expect(card(page, 'Todo', key)).toBeVisible();
    await expect(column(page, 'Backlog')).toHaveCount(0);
    await expect(showButton(page, 'Backlog')).toBeVisible();

    // another grouping shows every column; back to the status, still every one (unsaved)
    const group = async (by: string, key: string) => {
      await tabTo(page, page.getByRole('button', { name: tr('en', 'items.display.label'), exact: true }), { max: 80, backwards: true });
      await page.keyboard.press('Enter');
      const menu = page.getByRole('dialog', { name: tr('en', 'items.display.label') });
      await tabTo(page, menu.getByRole('combobox', { name: new RegExp(`^${tr('en', 'items.display.group_by')}`) }));
      await page.keyboard.press('Enter');
      await arrowTo(page, page.getByRole('option', { name: tr('en', by), exact: true }), key);
      await page.keyboard.press('Enter');
      await page.keyboard.press('Escape');
      await expect(menu).toBeHidden();
    };
    await group('items.group.by.priority', 'ArrowDown');
    await expect(hiddenArea(page)).toHaveCount(0);
    await group('items.group.by.state', 'ArrowUp');
    await expect(column(page, 'Backlog')).toBeVisible();
    await expect(hiddenArea(page)).toHaveCount(0);
    await expect(page.getByText(tr('en', 'items.save.unsaved'), { exact: true })).toBeVisible();
  } finally {
    await removeE2eView(page, view.id);
    await removeE2eProject(page, identifier);
  }
});

test('copies the key from the tab of a card and leaves the card closed', async ({ page }) => {
  await page.goto('/my-items');
  const { identifier, key } = await boardProject(page, 'copy');
  try {
    await page.goto(`/projects/${identifier}?layout=board`);
    await expect(card(page, 'Todo', key)).toBeVisible();
    await card(page, 'Todo', key).getByRole('button', { name: tr('en', 'items.key.copy', { key }) }).click();
    await expect.poll(() => page.evaluate(() => navigator.clipboard.readText())).toBe(key);
    // only the tab copies: no preview opened
    await expect(page.getByRole('dialog', { name: 'Preview' })).toHaveCount(0);
  } finally {
    await removeE2eProject(page, identifier);
  }
});

test('moves the cursor to the column before and after with ← and →', async ({ page }) => {
  await page.goto('/my-items');
  const { identifier, keys } = await boardProject(page, 'columns', ['Password reset']);
  const [login, password] = keys as [string, string];
  try {
    const workflow = (await allEntries(page, 'workflows')).find((entry) => entry.name === 'Agentur-Freigabe') as { states: { id: string; name: string }[] };
    const response = await api(page, 'POST', `/api/v1/work-items/${password}/transition`, { to_state_id: workflow.states.find((state) => state.name === 'In Progress')!.id });
    expect(response.status(), await response.text()).toBe(200);
    await openBoard(page, identifier, login);
    // → goes past the empty columns to the next card, ← back; nothing moves
    await page.keyboard.press('ArrowRight');
    await expect(card(page, 'In Progress', password)).toBeFocused();
    await page.keyboard.press('ArrowLeft');
    await expect(card(page, 'Todo', login)).toBeFocused();
    await page.reload();
    await expect(card(page, 'Todo', login)).toBeVisible();
    await expect(card(page, 'In Progress', password)).toBeVisible();
  } finally {
    await removeE2eProject(page, identifier);
  }
});

test('refuses a move the workflow does not allow and names it', async ({ page }) => {
  await page.goto('/my-items');
  const { identifier, key } = await boardProject(page, 'refuse');
  try {
    await openBoard(page, identifier, key);
    // from Todo the agency workflow leads nowhere to the left
    await page.keyboard.press('Shift+ArrowLeft');
    await expect(page.getByText(tr('en', 'items.board.reason.transition', { from: 'Todo', to: 'Backlog', workflow: 'Agentur-Freigabe' }))).toBeVisible();
    await expect(page.getByText(tr('en', 'items.board.not_moved', { key }))).toBeVisible();
    await expect(card(page, 'Todo', key)).toBeFocused();

    await page.reload();
    await expect(card(page, 'Todo', key)).toBeVisible();
  } finally {
    await removeE2eProject(page, identifier);
  }
});

test('changes the place of a card in its column with alt+arrow and keeps the focus on it', async ({ page }) => {
  await page.goto('/my-items');
  const { identifier, keys } = await boardProject(page, 'reorder', ['Password reset']);
  const [first, second] = keys as [string, string];
  const order = () => column(page, 'Todo').getByRole('article');
  try {
    await openBoard(page, identifier, first);
    await expect(order()).toHaveCount(2);

    // down: the card itself moves in the page and keeps the focus
    await page.keyboard.press('Alt+ArrowDown');
    await expect(order().first()).toHaveAccessibleName(new RegExp(`^${second} `));
    await expect(card(page, 'Todo', first)).toBeFocused();
    await expect(page.getByRole('status', { name: tr('en', 'items.board.announcements') })).toHaveText(
      tr('en', 'items.board.moved.place', { key: first, place: 2, count: 2, column: 'Todo' }),
    );

    await page.keyboard.press('Alt+ArrowUp');
    await expect(order().first()).toHaveAccessibleName(new RegExp(`^${first} `));
    await expect(card(page, 'Todo', first)).toBeFocused();
    // landed before the next move goes out
    await expect(page.getByRole('status', { name: tr('en', 'items.board.announcements') })).toHaveText(
      tr('en', 'items.board.moved.place', { key: first, place: 1, count: 2, column: 'Todo' }),
    );

    // the server has the order
    await page.keyboard.press('Alt+ArrowDown');
    await expect(card(page, 'Todo', first)).toBeFocused();
    await expect(page.getByRole('status', { name: tr('en', 'items.board.announcements') })).toHaveText(
      tr('en', 'items.board.moved.place', { key: first, place: 2, count: 2, column: 'Todo' }),
    );
    await page.reload();
    await expect(order().first()).toHaveAccessibleName(new RegExp(`^${second} `));
  } finally {
    await removeE2eProject(page, identifier);
  }
});

test('moves a card where the ranks ran out', async ({ page }) => {
  await page.goto('/my-items');
  const { identifier, keys } = await boardProject(page, 'ranks', ['Password reset', 'Profile page']);
  const [login, password, profile] = keys as [string, string, string];
  // Login form and Password reset leave no room between them: a rank between the two would be longer than 128 characters
  for (const [key, rank] of [
    [login, 'a0'],
    [password, `a0${'0'.repeat(125)}1`],
    [profile, 'a1'],
  ] as const) {
    const response = await api(page, 'PATCH', `/api/v1/work-items/${key}`, { rank });
    expect(response.status(), await response.text()).toBe(200);
  }
  const order = () => column(page, 'Todo').getByRole('article');
  try {
    await openBoard(page, identifier, login);
    await expect(order()).toHaveCount(3);
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowDown');
    await expect(card(page, 'Todo', profile)).toBeFocused();

    // the server makes room first, then the card takes its place between Login form and Password reset
    await page.keyboard.press('Alt+ArrowUp');
    await expect(page.getByRole('status', { name: tr('en', 'items.board.announcements') })).toHaveText(
      tr('en', 'items.board.moved.place', { key: profile, place: 2, count: 3, column: 'Todo' }),
    );
    await expect(order().nth(1)).toHaveAccessibleName(new RegExp(`^${profile} `));
    await expect(card(page, 'Todo', profile)).toBeFocused();
    await expect(page.getByText(tr('en', 'items.board.not_moved', { key: profile }))).toHaveCount(0);

    await page.reload();
    await expect(order().nth(0)).toHaveAccessibleName(new RegExp(`^${login} `));
    await expect(order().nth(1)).toHaveAccessibleName(new RegExp(`^${profile} `));
    await expect(order().nth(2)).toHaveAccessibleName(new RegExp(`^${password} `));
  } finally {
    await removeE2eProject(page, identifier);
  }
});

/** Drags a card with the mouse: pressed, past the 5 px that start a drag, then over the target in steps, let go. */
async function dragCard(page: Page, from: Locator, to: Locator) {
  const start = (await from.boundingBox())!;
  const end = (await to.boundingBox())!;
  await page.mouse.move(start.x + start.width / 2, start.y + start.height / 2);
  await page.mouse.down();
  await page.mouse.move(start.x + start.width / 2 + 12, start.y + start.height / 2 + 6, { steps: 4 });
  await page.mouse.move(end.x + end.width / 2, end.y + 160, { steps: 20 });
  await page.mouse.up();
}

test.describe('with the mouse on a wide screen', () => {
  test.use({ viewport: { width: 1920, height: 1080 } });

  test('drags a card from Todo to Done and gets it back with the reason', async ({ page }) => {
    await page.goto('/my-items');
    const { identifier, key } = await boardProject(page, 'drag refuse');
    try {
      await page.goto(`/projects/${identifier}?layout=board`);
      await expect(card(page, 'Todo', key)).toBeVisible();
      await expect(column(page, 'Done')).toBeInViewport();

      // the agency workflow leads from Todo to In Progress only (Flow 2)
      await dragCard(page, card(page, 'Todo', key), column(page, 'Done'));
      const toast = page.getByRole('status').filter({ hasText: tr('en', 'items.board.not_moved', { key }) });
      await expect(toast).toContainText(tr('en', 'items.board.reason.transition', { from: 'Todo', to: 'Done', workflow: 'Agentur-Freigabe' }));
      await expect(card(page, 'Todo', key)).toBeVisible();
      await expect(card(page, 'Done', key)).toHaveCount(0);
      await expect(card(page, 'Todo', key)).toBeFocused();

      await page.reload();
      await expect(card(page, 'Todo', key)).toBeVisible();
    } finally {
      await removeE2eProject(page, identifier);
    }
  });

  test('drags a card to In Progress and keeps it there after reload', async ({ page }) => {
    await page.goto('/my-items');
    const { identifier, key } = await boardProject(page, 'drag move');
    try {
      await page.goto(`/projects/${identifier}?layout=board`);
      await expect(card(page, 'Todo', key)).toBeVisible();

      await dragCard(page, card(page, 'Todo', key), column(page, 'In Progress'));
      await expect(card(page, 'In Progress', key)).toBeVisible();
      await expect(card(page, 'Todo', key)).toHaveCount(0);
      // the card in its new column has the focus, the keys go on from there
      await expect(card(page, 'In Progress', key)).toBeFocused();
      await expect(page.getByRole('status', { name: tr('en', 'items.board.announcements') })).toHaveText(
        tr('en', 'items.board.moved.state', { key, state: 'In Progress' }),
      );

      // the server has it
      await page.reload();
      await expect(card(page, 'In Progress', key)).toBeVisible();
    } finally {
      await removeE2eProject(page, identifier);
    }
  });
});

test('creates an item with the quick add of a column', async ({ page }) => {
  await page.goto('/my-items');
  const { identifier, key } = await boardProject(page, 'quick add');
  const title = `Quick ${runId()}`;
  try {
    await page.goto(`/projects/${identifier}?layout=board`);
    await expect(card(page, 'Todo', key)).toBeVisible();
    const add = column(page, 'Todo').getByRole('button', { name: tr('en', 'items.board.quick_add.open', { column: 'Todo' }) });
    await tabTo(page, add, { max: 80 });
    await page.keyboard.press('Enter');

    const field = page.getByRole('textbox', { name: tr('en', 'items.board.quick_add.label', { column: 'Todo' }) });
    await expect(field).toBeFocused();
    await page.keyboard.type(title);
    await page.keyboard.press('Enter');
    const made = column(page, 'Todo').getByRole('article', { name: new RegExp(`^${identifier}-2 ${title}`) });
    await expect(made).toBeVisible();
    await expect(page.getByRole('status', { name: tr('en', 'items.board.announcements') })).toHaveText(
      tr('en', 'items.board.created', { key: `${identifier}-2`, column: 'Todo' }),
    );
    // ready for the next one; Escape closes it and gives the focus back to the "+"
    await expect(field).toHaveValue('');
    await expect(field).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(field).toHaveCount(0);
    await expect(add).toBeFocused();

    // the server has it, in Todo
    await page.reload();
    await expect(made).toBeVisible();
  } finally {
    await removeE2eProject(page, identifier);
  }
});

test.describe('the wheel over a column', () => {
  /** A project with the standard workflow (six columns, wider than the screen) and 14 items in Backlog. */
  async function wideBoard(page: Page, what: string) {
    const project = await createE2eProject(page, name(what));
    for (let i = 1; i <= 14; i++) await createItem(page, { project_id: project.id, title: `Wheel item ${i}` });
    await page.goto(`/projects/${project.identifier}?layout=board`);
    const board = page.getByRole('group', { name: tr('en', 'items.board.label') });
    await expect(column(page, 'Backlog').getByRole('article').first()).toBeVisible();
    expect(await board.evaluate((el) => el.scrollWidth > el.clientWidth)).toBe(true);
    const list = column(page, 'Backlog').locator('[data-board-list]');
    const box = (await list.boundingBox())!;
    await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
    return { identifier: project.identifier, board, list };
  }

  test('scrolls the board sideways with the wheel over a column', async ({ page }) => {
    test.skip(isPhone(page), 'a phone is swiped, there is no wheel');
    await page.goto('/my-items');
    const { identifier, board } = await wideBoard(page, 'wheel x');
    try {
      await page.mouse.wheel(300, 0);
      await expect.poll(() => board.evaluate((el) => el.scrollLeft)).toBeGreaterThan(0);
    } finally {
      await removeE2eProject(page, identifier);
    }
  });

  test('keeps the vertical wheel in the column', async ({ page }) => {
    test.skip(isPhone(page), 'a phone is swiped, there is no wheel');
    await page.goto('/my-items');
    const { identifier, board, list } = await wideBoard(page, 'wheel y');
    try {
      const before = await board.evaluate((el) => el.scrollLeft);
      await page.mouse.wheel(0, 300);
      await expect.poll(() => list.evaluate((el) => el.scrollTop)).toBeGreaterThan(0);
      expect(await board.evaluate((el) => el.scrollLeft)).toBe(before);
    } finally {
      await removeE2eProject(page, identifier);
    }
  });

  /** The page is no higher than the window, and the wheel over a column and over the toolbar leaves it where it is. */
  async function pageStays(page: Page, list: Locator) {
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollHeight - document.documentElement.clientHeight)).toBeLessThanOrEqual(0);
    const box = (await list.boundingBox())!;
    await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
    const before = await list.evaluate((el) => el.scrollTop);
    await page.mouse.wheel(0, 300);
    await expect.poll(() => list.evaluate((el) => el.scrollTop)).toBeGreaterThan(before);
    // the column at its end: the wheel goes on to the page, which has nowhere to go
    await page.mouse.wheel(0, 3000);
    const toolbar = (await page.locator('[data-items-toolbar]').boundingBox())!;
    await page.mouse.move(toolbar.x + toolbar.width / 2, toolbar.y + toolbar.height / 2);
    await page.mouse.wheel(0, 300);
    await page.waitForTimeout(200);
    expect(await page.evaluate(() => window.scrollY)).toBe(0);
  }

  /** Selects the first card of the list with x: the bulk bar stands below the toolbar. */
  async function selectFirst(page: Page, list: Locator) {
    await tabTo(page, list.getByRole('article').first(), { max: 80 });
    await page.keyboard.press('x');
    await expect(page.getByRole('group', { name: tr('en', 'items.bulk.label') })).toBeVisible();
  }

  test('scrolls only the columns, not the page, also with the filter bar and the selection (WEBU-106)', async ({ page }) => {
    await page.goto('/my-items');
    const { identifier, board, list } = await wideBoard(page, 'page');
    try {
      await pageStays(page, list);
      await selectFirst(page, list);
      await pageStays(page, list);

      // a filter: the filter bar and the unsaved changes make the toolbar higher
      const backlog = encodeURIComponent(JSON.stringify([{ field: 'state_category', op: 'in', value: ['backlog'] }]));
      await page.goto(`/projects/${identifier}?layout=board&filter=${backlog}`);
      await expect(page.getByText(tr('en', 'items.save.unsaved'), { exact: true }).first()).toBeVisible();
      await pageStays(page, list);

      // the filter and the selection together: on a phone the board keeps its least height (22rem) and the page scrolls,
      // but never further than to the end of the board
      await selectFirst(page, list);
      await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
      await expect.poll(() => board.evaluate((el) => Math.round(el.getBoundingClientRect().bottom))).toBeLessThanOrEqual(await page.evaluate(() => document.documentElement.clientHeight));
      expect(await board.evaluate((el) => el.getBoundingClientRect().height)).toBeGreaterThanOrEqual(352);
    } finally {
      await removeE2eProject(page, identifier);
    }
  });
});
