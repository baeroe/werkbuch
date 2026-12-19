import type { Page } from '@playwright/test';
import { expect, test } from '../fixtures';
import { api, createE2eProject, createE2eView, createItem, pressMod, removeE2eProject, removeE2eView, runId, tabTo, tr, variant } from '../helpers';

// Deferring an item (WEBU-141) with the keyboard only, signed in as the e2e person (playwright.config.ts), in English.
// Each test works in a project of its own (`E2E …`, removed in `finally`); its items come over the API. The day lies
// far ahead, so it is after today on every day the suite runs; day and month are the same, so the date field takes it
// whatever order the browser gives its parts.

const name = (what: string) => `E2E defer ${what} ${variant()} ${runId()}`;
const DAY = '2099-04-04';
const TYPED = '04042099';

/** The hint of a list that leaves deferred items out: "<n> deferred" (other specs may defer items of the e2e person too). */
const hint = (page: Page) => page.getByRole('button', { name: /^\d+ deferred$/ });

test('defers an item from the palette, leaves its list, shows it with ":count deferred" after a reload too, and lifts it (WEBU-141)', async ({ page }) => {
  await page.goto('/');
  const me = (await (await api(page, 'GET', '/api/v1/me')).json()) as { data: { id: string } };
  const project = await createE2eProject(page, name('mine'));
  const title = `No budget yet ${variant()} ${runId()}`;
  const { key } = await createItem(page, { project_id: project.id, title, assignee_id: me.data.id });
  try {
    await page.goto(`/items/${key}`);
    const heading = page.getByRole('heading', { level: 1, name: title });
    await expect(heading).toBeVisible();

    // the palette: "Defer …" opens the dialog
    // the item commands act once the fields of the item are there
    await expect(page.getByRole('complementary', { name: tr('en', 'items.detail.fields.label') }).getByRole('combobox', { name: new RegExp(`^${tr('en', 'items.fields.state.label')}: `) })).toBeVisible();
    await pressMod(page, 'k');
    const palette = page.getByRole('dialog', { name: tr('en', 'palette.title') });
    await expect(palette.getByRole('combobox', { name: tr('en', 'palette.input') })).toBeFocused();
    await page.keyboard.type(tr('en', 'items.commands.defer').replace(' …', ''));
    await expect(palette.getByRole('option', { name: new RegExp(`^${tr('en', 'items.commands.defer')}`) })).toHaveAttribute('aria-selected', 'true');
    await page.keyboard.press('Enter');
    const dialog = page.getByRole('dialog', { name: tr('en', 'items.defer.title', { key }) });
    const until = dialog.getByLabel(tr('en', 'items.defer.until'));
    await tabTo(page, until);
    await page.keyboard.type(TYPED);
    await expect(until).toHaveValue(DAY);
    await tabTo(page, dialog.getByRole('textbox', { name: tr('en', 'items.defer.reason') }));
    await page.keyboard.type('The customer has a budget again in spring');
    await pressMod(page, 'Enter');
    await expect(dialog).toBeHidden();
    const note = page.locator('[data-deferred-note]');
    await expect(note).toContainText(tr('en', 'items.deferred.mark', { day: '' }).trim());
    await expect(page.getByText('The customer has a budget again in spring')).toBeVisible();

    // the list of the project leaves it out and says so; one key shows it, with its mark
    await page.goto(`/projects/${project.identifier}`);
    await expect(hint(page)).toBeVisible();
    await expect(page.getByText(title)).toHaveCount(0);
    await tabTo(page, hint(page), { max: 80 });
    await page.keyboard.press('Enter');
    await expect(page.getByText(title)).toBeVisible();
    await expect(page.locator('[data-deferred]').first()).toBeVisible();
    // the list remembers it (WEBU-92)
    await page.reload();
    await expect(page.getByText(title)).toBeVisible();

    // lifted at the item: back without a mark
    await page.goto(`/items/${key}`);
    await expect(note).toBeVisible();
    await tabTo(page, note.getByRole('button', { name: tr('en', 'items.defer.lift') }), { max: 80 });
    await page.keyboard.press('Enter');
    await expect(note).toBeHidden();
    await expect(heading).toBeFocused();
  } finally {
    await removeE2eProject(page, project.identifier);
  }
});

test('shows the deferred items of a view and saves it with the view (WEBU-141)', async ({ page }) => {
  await page.goto('/');
  const project = await createE2eProject(page, name('view'));
  const { key } = await createItem(page, { project_id: project.id, title: 'Waiting for the customer' });
  await api(page, 'PATCH', `/api/v1/work-items/${key}`, { deferred_until: DAY });
  const view = await createE2eView(page, { name: 'deferred', filter: { version: 1, conditions: [{ field: 'project', op: 'is', value: project.id }] } });
  try {
    await page.goto(`/views/${view.id}`);
    await expect(hint(page)).toBeVisible();
    await expect(page.getByText('Waiting for the customer')).toHaveCount(0);

    await tabTo(page, page.getByRole('button', { name: tr('en', 'items.display.label'), exact: true }), { max: 80, backwards: true });
    await page.keyboard.press('Enter');
    const menu = page.getByRole('dialog', { name: tr('en', 'items.display.label') });
    await tabTo(page, menu.getByRole('switch', { name: tr('en', 'items.display.deferred') }));
    await page.keyboard.press('Space');
    await page.keyboard.press('Escape');
    await expect(menu).toBeHidden();
    await expect(page.getByText('Waiting for the customer')).toBeVisible();
    // a view keeps it in the address until it is saved
    await expect(page).toHaveURL(/[?&]deferred=1/);
    await tabTo(page, page.getByRole('button', { name: tr('en', 'items.save.save'), exact: true }), { max: 80, backwards: true });
    await page.keyboard.press('Enter');
    await expect(page.getByText(tr('en', 'items.save.unsaved'), { exact: true })).toBeHidden();
    await expect(page).not.toHaveURL(/[?&]deferred=/);

    await page.reload();
    await expect(page.getByText('Waiting for the customer')).toBeVisible();
    await expect(hint(page)).toHaveCount(0);
  } finally {
    await removeE2eView(page, view.id);
    await removeE2eProject(page, project.identifier);
  }
});
