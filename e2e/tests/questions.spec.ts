import type { Page } from '@playwright/test';
import { expect, test } from '../fixtures';
import { api, arrowTo, createE2eProject, createItem, pressMod, removeE2eProject, runId, tabTo, tr, variant } from '../helpers';

// Questions at an item (WEBU-247) with the keyboard only, signed in as the e2e person (an org admin, so it may answer a
// secret), in English. Each test works in a project of its own (`E2E …`, removed in `finally`); the questions it answers
// come over the API before the first key.

const name = (what: string) => `E2E questions ${what} ${variant()} ${runId()}`;

async function me(page: Page): Promise<string> {
  return ((await (await api(page, 'GET', '/api/v1/me')).json()) as { data: { id: string } }).data.id;
}

async function ask(page: Page, key: string, body: Record<string, unknown>): Promise<void> {
  const response = await api(page, 'POST', `/api/v1/work-items/${key}/questions`, body);
  expect(response.status(), await response.text()).toBe(201);
}

test('answers a question with a button and a secret with the keyboard only (WEBU-247)', async ({ page }) => {
  await page.goto('/my-items');
  const project = await createE2eProject(page, name('answer'));
  const { key } = await createItem(page, { project_id: project.id, title: `Newsletter block ${variant()} ${runId()}` });
  const variable = `E2E_KEY_${runId()}`.toUpperCase().replace(/[^A-Z0-9_]/g, '_');
  const secret = `s3cret-${runId()}`;
  try {
    const addressee_id = await me(page);
    await ask(page, key, { addressee_id, summary: 'Should the newsletter block go on the start page?', options: [{ id: 'yes', label: 'Ship it' }, { id: 'no', label: 'Not yet' }] });
    await ask(page, key, { addressee_id, summary: 'The maps need their key.', input: { kind: 'secret', label: 'Maps key', variable } });
    await page.goto(`/items/${key}`);
    const cards = page.locator('[data-question-card]');
    await expect(cards).toHaveCount(2);

    // the button sends with the note typed before
    const first = cards.filter({ hasText: 'newsletter block' });
    await tabTo(page, first.getByRole('textbox', { name: tr('en', 'questions.card.note') }), { max: 60 });
    await page.keyboard.type('After the launch');
    await tabTo(page, first.getByRole('button', { name: 'Not yet' }));
    await page.keyboard.press('Enter');
    await expect(cards).toHaveCount(1);
    await expect(page.locator('[data-question-answer]').filter({ hasText: 'After the launch' })).toContainText('Not yet');

    // the secret is hidden while typed and goes with Enter; the item shows only the variable it set
    const field = cards.getByLabel('Maps key');
    await expect(field).toHaveAttribute('type', 'password');
    await tabTo(page, field, { max: 60 });
    await page.keyboard.type(secret);
    await page.keyboard.press('Enter');
    await expect(cards).toHaveCount(0);
    await expect(page.locator('[data-question-answer]').filter({ hasText: tr('en', 'questions.answer.variable', { name: variable }) })).toBeVisible();
    await expect(page.getByText(secret)).toHaveCount(0);
  } finally {
    await removeE2eProject(page, project.identifier);
  }
});

test('asks a question from the palette with the keyboard only (WEBU-247)', async ({ page }) => {
  await page.goto('/my-items');
  const project = await createE2eProject(page, name('ask'));
  const { key } = await createItem(page, { project_id: project.id, title: `Footer links ${variant()} ${runId()}` });
  try {
    await page.goto(`/items/${key}`);
    // the item commands act once the fields of the item are there
    await expect(page.getByRole('complementary', { name: tr('en', 'items.detail.fields.label') }).getByRole('combobox', { name: new RegExp(`^${tr('en', 'items.fields.state.label')}: `) })).toBeVisible();
    await pressMod(page, 'k');
    const palette = page.getByRole('dialog', { name: tr('en', 'palette.title') });
    await expect(palette.getByRole('combobox', { name: tr('en', 'palette.input') })).toBeFocused();
    await page.keyboard.type(tr('en', 'items.commands.ask').replace(' …', ''));
    await expect(palette.getByRole('option', { name: new RegExp(`^${tr('en', 'items.commands.ask')}`) })).toHaveAttribute('aria-selected', 'true');
    await page.keyboard.press('Enter');

    const dialog = page.getByRole('dialog', { name: tr('en', 'questions.ask.title', { key }) });
    const addressee = dialog.getByRole('combobox', { name: new RegExp(tr('en', 'questions.ask.addressee')) });
    await tabTo(page, addressee);
    await page.keyboard.press('Enter');
    await arrowTo(page, page.getByRole('option', { name: 'Erik Ende' }), 'ArrowDown', 30);
    await page.keyboard.press('Enter');
    await tabTo(page, dialog.getByRole('textbox', { name: tr('en', 'questions.ask.summary') }));
    await page.keyboard.type('Which links go into the footer?');
    await tabTo(page, dialog.getByRole('textbox', { name: tr('en', 'questions.ask.options') }));
    await page.keyboard.type('Imprint only');
    await page.keyboard.press('Enter');
    await page.keyboard.type('Imprint and privacy');
    await pressMod(page, 'Enter');
    await expect(dialog).toBeHidden();

    const card = page.locator('[data-question-card]');
    await expect(card.getByRole('heading', { name: tr('en', 'questions.card.title', { asker: 'Erik Ende', addressee: 'Erik Ende' }) })).toBeVisible();
    await expect(card.getByRole('button', { name: 'Imprint and privacy' })).toBeVisible();
  } finally {
    await removeE2eProject(page, project.identifier);
  }
});

test('shows a question asked and answered elsewhere without a reload (WEBU-247)', async ({ page }) => {
  await page.goto('/my-items');
  const project = await createE2eProject(page, name('live'));
  const { key } = await createItem(page, { project_id: project.id, title: `Live question ${variant()} ${runId()}` });
  try {
    await page.goto(`/items/${key}`);
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    const card = page.locator('[data-question-card]');
    await expect(card).toHaveCount(0);

    const response = await api(page, 'POST', `/api/v1/work-items/${key}/questions`, { addressee_id: await me(page), summary: 'Asked elsewhere?', options: [{ id: 'yes', label: 'Yes' }] });
    expect(response.status()).toBe(201);
    await expect(card).toContainText('Asked elsewhere?');

    const { data } = (await response.json()) as { data: { id: string } };
    expect((await api(page, 'POST', `/api/v1/questions/${data.id}/answer`, { option_id: 'yes' })).status()).toBe(200);
    // the answer goes through the queue (`queue:listen` starts PHP per job, A301) before it is broadcast
    await expect(card).toHaveCount(0, { timeout: 15_000 });
    await expect(page.locator(`[data-question-answer="${data.id}"]`)).toContainText('Yes');
  } finally {
    await removeE2eProject(page, project.identifier);
  }
});
