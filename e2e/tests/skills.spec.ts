import type { Page } from '@playwright/test';
import { expect, test } from '../fixtures';
import { api, arrowTo, createE2eProject, pressMod, removeE2eProject, runId, tabTo, tr, variant } from '../helpers';

// Settings → Skills and Project → Agents → Skills (WEBU-169) as the e2e person (Erik Ende, org admin), in English: a
// skill is created, changed and restored, proposals are approved, taken over with changes and rejected, and a skill is
// switched on in a project, all with the keyboard only. The proposals come from the org admin over the API (an agent
// needs a run). Skills and proposals are named `e2e-…` and go in `finally`.

const label = (key: string, params: Record<string, string | number> = {}) => tr('en', key, params);
const name = (what: string) => `e2e-${variant()}-${runId()}-${what}`.toLowerCase();

type Stored = { id: string; name: string; description: string; version: number; active: boolean };

/** The skills of this test as the session reads them. */
async function storedSkills(page: Page): Promise<Stored[]> {
  const response = await api(page, 'GET', '/api/v1/skills?per_page=100');
  return ((await response.json()) as { data: Stored[] }).data.filter((entry) => entry.name.startsWith(name('')));
}

async function removeSkills(page: Page): Promise<void> {
  for (const skill of await storedSkills(page)) await api(page, 'DELETE', `/api/v1/skills/${skill.id}`);
  // an open proposal of a new skill has no skill to go with: rejecting it closes it
  const response = await api(page, 'GET', '/api/v1/skill-proposals?filter[status]=open&per_page=100');
  for (const proposal of ((await response.json()) as { data: { id: string; name: string }[] }).data.filter((entry) => entry.name.startsWith(name('')))) {
    await api(page, 'POST', `/api/v1/skill-proposals/${proposal.id}/reject`, { reason: 'e2e' });
  }
}

async function createSkill(page: Page, what: string): Promise<Stored> {
  const response = await api(page, 'POST', '/api/v1/skills', { name: name(what), description: 'When you write release notes.', body: '# Release notes\n\nNewest first.' });
  expect(response.status(), await response.text()).toBe(201);
  return ((await response.json()) as { data: Stored }).data;
}

async function propose(page: Page, input: Record<string, string>): Promise<void> {
  const response = await api(page, 'POST', '/api/v1/skill-proposals', { description: 'When you write release notes or a changelog.', body: 'Newest first, with the date.', reason: 'Built it twice by hand.', ...input });
  expect(response.status(), await response.text()).toBe(201);
}

/** Tabs to a button and presses it. */
async function pressButton(page: Page, button: ReturnType<Page['getByRole']>, max = 80): Promise<void> {
  await tabTo(page, button, { max });
  await page.keyboard.press('Enter');
}

test('creates, changes and restores a skill with the keyboard', async ({ page }) => {
  const skill = name('notes');
  try {
    await page.goto('/settings/skills');
    await expect(page.getByRole('heading', { level: 2, name: label('settings.org.section.skills') })).toBeVisible();

    await pressButton(page, page.getByRole('button', { name: label('settings.skills.create') }).first());
    let dialog = page.getByRole('dialog', { name: label('settings.skills.dialog.new_title') });
    await expect(dialog).toBeVisible();
    await tabTo(page, dialog.getByRole('textbox', { name: label('settings.skills.dialog.name') }));
    await page.keyboard.type(skill);
    await tabTo(page, dialog.getByRole('textbox', { name: label('settings.skills.dialog.description_label') }));
    await page.keyboard.type('When you write release notes.');
    await tabTo(page, dialog.getByRole('textbox', { name: label('settings.skills.dialog.body') }));
    await page.keyboard.type('Newest first.');
    await pressMod(page, 'Enter');
    await expect(dialog).toBeHidden();
    const card = page.getByRole('article', { name: skill });
    await expect(card.getByText(label('settings.skills.version', { number: 1 }))).toBeVisible();

    await pressButton(page, card.getByRole('button', { name: label('settings.skills.edit_named', { name: skill }) }));
    dialog = page.getByRole('dialog', { name: label('settings.skills.dialog.edit_title', { name: skill }) });
    const body = dialog.getByRole('textbox', { name: label('settings.skills.dialog.body') });
    await expect(body).toHaveValue('Newest first.');
    await tabTo(page, body);
    await pressMod(page, 'a');
    await page.keyboard.type('Newest first. With the date.');
    await pressMod(page, 'Enter');
    await expect(dialog).toBeHidden();
    await expect(card.getByText(label('settings.skills.version', { number: 2 }))).toBeVisible();

    await pressButton(page, card.getByRole('button', { name: label('settings.skills.versions_named', { name: skill }) }));
    dialog = page.getByRole('dialog', { name: label('settings.skills.versions_dialog.title', { name: skill }) });
    await expect(dialog.getByText('Newest first. With the date.')).toBeVisible();
    await tabTo(page, dialog.getByRole('radio', { checked: true }));
    await arrowTo(page, dialog.getByRole('radio', { name: new RegExp(`^${label('settings.skills.version', { number: 1 })} `) }));
    await expect(dialog.getByText('Newest first.', { exact: true })).toBeVisible();
    await pressButton(page, dialog.getByRole('button', { name: label('settings.skills.versions_dialog.restore') }));
    await expect(dialog).toBeHidden();
    await expect(card.getByText(label('settings.skills.version', { number: 3 }))).toBeVisible();
    expect((await storedSkills(page))[0]!.version).toBe(3);
  } finally {
    await removeSkills(page);
  }
});

test('approves, takes over and rejects proposals of skills with the keyboard', async ({ page }) => {
  try {
    const changed = await createSkill(page, 'changed');
    const rejected = await createSkill(page, 'rejected');
    await propose(page, { skill_id: changed.id });
    await propose(page, { name: name('new') });
    await propose(page, { skill_id: rejected.id });
    await page.goto('/settings/skills');

    // a change: taken over with changes
    await pressButton(page, page.getByRole('button', { name: label('settings.skills.review_named', { name: changed.name }) }));
    let dialog = page.getByRole('dialog', { name: label('settings.skills.proposal.title', { name: changed.name }) });
    await expect(dialog.getByText('Built it twice by hand.')).toBeVisible();
    await expect(dialog.getByRole('heading', { name: label('settings.skills.proposal.valid', { number: 1 }) })).toBeVisible();
    await pressButton(page, dialog.getByRole('button', { name: label('settings.skills.proposal.take_over') }));
    dialog = page.getByRole('dialog', { name: label('settings.skills.dialog.take_over_title', { name: changed.name }) });
    const body = dialog.getByRole('textbox', { name: label('settings.skills.dialog.body') });
    await expect(body).toHaveValue('Newest first, with the date.');
    await tabTo(page, body);
    await pressMod(page, 'a');
    await page.keyboard.type('Newest first, with the date. Keep it short.');
    await pressMod(page, 'Enter');
    await expect(dialog).toBeHidden();
    await expect(page.getByRole('article', { name: changed.name }).getByText(label('settings.skills.version', { number: 2 }))).toBeVisible();

    // a new skill: approved as it is
    await pressButton(page, page.getByRole('button', { name: label('settings.skills.review_named', { name: name('new') }) }));
    dialog = page.getByRole('dialog', { name: label('settings.skills.proposal.title', { name: name('new') }) });
    await expect(dialog.getByText(label('settings.skills.proposal.new_skill'))).toBeVisible();
    await pressButton(page, dialog.getByRole('button', { name: label('settings.skills.proposal.approve') }));
    await expect(dialog).toBeHidden();
    await expect(page.getByRole('article', { name: name('new') }).getByText(label('settings.skills.state.active'))).toBeVisible();

    // a change: rejected with a reason
    await pressButton(page, page.getByRole('button', { name: label('settings.skills.review_named', { name: rejected.name }) }));
    dialog = page.getByRole('dialog', { name: label('settings.skills.proposal.title', { name: rejected.name }) });
    // while the proposal loads, "Reject" is blocked and Enter does nothing
    await expect(dialog.getByRole('heading', { name: label('settings.skills.proposal.valid', { number: 1 }) })).toBeVisible();
    await pressButton(page, dialog.getByRole('button', { name: label('settings.skills.proposal.reject') }));
    await expect(dialog.getByRole('textbox', { name: label('settings.skills.proposal.reject_reason') })).toBeFocused();
    await page.keyboard.type('The changelog is another skill.');
    await pressButton(page, dialog.getByRole('button', { name: label('settings.skills.proposal.reject') }));
    await expect(dialog).toBeHidden();
    await expect(page.getByRole('article', { name: rejected.name }).getByText(label('settings.skills.open_proposal'))).toBeHidden();
  } finally {
    await removeSkills(page);
  }
});

test('switches a skill on and off in a project with the keyboard', async ({ page }) => {
  const project = await createE2eProject(page, `E2E ${variant()} ${runId()} skills`);
  try {
    const skill = await createSkill(page, 'project');
    await page.goto(`/projects/${project.identifier}/settings/agents`);
    const card = page.getByRole('region', { name: label('settings.project.agents.skills.title') });
    await expect(card.getByText(label('settings.project.agents.skills.description'))).toBeVisible();

    const toggle = card.getByRole('switch', { name: skill.name });
    await tabTo(page, toggle, { max: 160 });
    await page.keyboard.press('Space');
    await expect(page.getByText(label('settings.project.agents.skills.switched_on', { name: skill.name }))).toBeVisible();
    await expect(toggle).toBeChecked();
    const read = await api(page, 'GET', `/api/v1/projects/${project.id}/skills`);
    expect(((await read.json()) as { data: { id: string; enabled: boolean }[] }).data.find((entry) => entry.id === skill.id)?.enabled).toBe(true);

    await page.keyboard.press('Space');
    await expect(page.getByText(label('settings.project.agents.skills.switched_off', { name: skill.name }))).toBeVisible();
    await expect(toggle).not.toBeChecked();
  } finally {
    await removeSkills(page);
    await removeE2eProject(page, project.identifier);
  }
});
