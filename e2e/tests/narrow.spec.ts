import type { Page } from '@playwright/test';
import { expect, test } from '../fixtures';
import { tr } from '../helpers';

// Below 768 px (md) werkbuch shows only a notice, from 768 px the page as it is; a resize switches without a reload.

async function narrowThenWide(page: Page, path: string, title: string): Promise<void> {
  await page.setViewportSize({ width: 600, height: 800 });
  await page.goto(path);
  const notice = page.getByRole('heading', { level: 1, name: tr('en', 'shell.narrow.title') });
  const heading = page.getByRole('heading', { level: 1, name: title });
  await expect(notice).toBeVisible();
  await expect(page.getByText(tr('en', 'shell.narrow.description'))).toBeVisible();
  await expect(heading).toBeHidden();
  // nothing under the notice takes the focus
  await page.keyboard.press('Tab');
  expect(await page.evaluate(() => document.activeElement === document.body)).toBe(true);
  // nor a shortcut: "?" would open the shortcut help behind the notice, in the same frame
  await page.keyboard.press('?');
  await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  await expect(page.locator('[role="dialog"]')).toHaveCount(0);

  await page.evaluate(() => Object.assign(window, { narrowMarker: true }));
  await page.setViewportSize({ width: 768, height: 800 });
  await expect(heading).toBeVisible();
  await expect(notice).toBeHidden();
  expect(await page.evaluate(() => 'narrowMarker' in window), 'no reload').toBe(true);
}

test('covers a page of a signed-in person below 768 px', async ({ page }) => {
  await narrowThenWide(page, '/my-items', tr('en', 'items.my.title'));
});

test('covers the sign-in below 768 px', async ({ page }) => {
  await page.context().clearCookies();
  await narrowThenWide(page, '/login', tr('en', 'login.title'));
});
