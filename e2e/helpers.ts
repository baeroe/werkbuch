/*
 * What the specs share: the texts of the app, the people of the seeders, the keyboard sign-in and the mails in Mailpit.
 */

import { execFileSync, spawnSync } from 'node:child_process';
import { createHash, createHmac } from 'node:crypto';
import { crc32, deflateSync } from 'node:zlib';
import { existsSync, readdirSync, readFileSync, rmSync } from 'node:fs';
import path from 'node:path';
import { isMac } from '../resources/js/lib/platform';
import { expect, request, test, type APIRequestContext, type APIResponse, type Browser, type BrowserContext, type Locator, type Page } from '@playwright/test';

export const ROOT = path.resolve(import.meta.dirname, '..');

/** Session of the setup project (git-ignored), shared by every test that does not sign in itself. */
export const AUTH_FILE = path.join(import.meta.dirname, '.auth/user.json');

/** The languages of the docs screenshots (tests/docs-seed.setup.ts, tests/docs-screenshots.spec.ts). */
export type DocsLocale = 'en' | 'de';

/** The session of Mara in the demo of a language for the docs screenshots (git-ignored, like the other sessions). */
export const docsAuthFile = (locale: DocsLocale): string => path.join(import.meta.dirname, `.auth/docs-${locale}.json`);

/** Stops or starts daemons of DDEV (.ddev/config.yaml, `webextradaemons:<name>` in supervisord) and reads their state back. */
function daemons(action: 'stop' | 'start', names: string[]): void {
  const programs = names.map((name) => `webextradaemons:${name}`);
  execFileSync('ddev', ['exec', 'supervisorctl', action, ...programs], { cwd: ROOT, stdio: 'ignore' });
  // `supervisorctl` answers 0 even when it refuses, and `status` exits with 3 for a stopped program: read its output
  const status = spawnSync('ddev', ['exec', 'supervisorctl', 'status', ...programs], { cwd: ROOT, encoding: 'utf8' }).stdout.trim();
  const wanted = action === 'stop' ? 'STOPPED' : 'RUNNING';
  const lines = status.split('\n');
  if (lines.length !== programs.length || !lines.every((line) => line.includes(wanted))) {
    throw new Error(`Not every daemon is ${wanted} after supervisorctl ${action}: ${status}`);
  }
}

/**
 * Stops or starts the scheduler daemon of DDEV (throws when supervisord does not report it so): the run of the docs
 * screenshots holds it for its whole length, so neither a template, the night, a reminder nor a prune touches the demo
 * between seeding and shot.
 */
export function schedulerDaemon(action: 'stop' | 'start'): void {
  daemons(action, ['scheduler']);
}

/**
 * Stops or starts the three queue workers of DDEV (throws when supervisord does not report it so), around a
 * `migrate:fresh`: an event a worker consumes during an `alter table users` locks a row of `events` and then reads
 * `users`, a cycle MariaDB never detects, and the ALTER fails after 50 s (WEBU-341).
 */
export function queueDaemons(action: 'stop' | 'start'): void {
  daemons(action, ['queue', 'queue-index', 'queue-webhooks']);
}

/** The sessions of `signedInContext()`, one file per account (`<email>.json`, git-ignored). */
const ACCOUNT_AUTH_DIR = path.join(import.meta.dirname, '.auth');

/** Before a run (global-setup.ts): the sessions of the accounts of the last run go, the seeder has set them back. */
export function forgetAccountSessions(): void {
  if (!existsSync(ACCOUNT_AUTH_DIR)) return;
  for (const file of readdirSync(ACCOUNT_AUTH_DIR)) {
    if (file.includes('@')) rmSync(path.join(ACCOUNT_AUTH_DIR, file));
  }
}

/** Artisan of the app under test: `E2E_ARTISAN ?? 'ddev artisan'` (`php artisan` in CI). */
export function artisan(...args: string[]): void {
  const [command, ...prefix] = (process.env.E2E_ARTISAN ?? 'ddev artisan').split(/\s+/).filter(Boolean);
  execFileSync(command!, [...prefix, ...args], { cwd: ROOT, stdio: 'inherit' });
}

/**
 * Empties the cache of the app under test: the limits of sign-in, password reset and invitation (they count per address
 * and account and would strike with the projects within a minute; Pest tests the limits) and the codes of the second
 * factor used so far. Only a spec that signs in or resets a lot calls it (`beforeAll`), `global-setup.ts` once per run and
 * `signedInContext()` before a first sign-in; the other specs never need it, and it must not run while another spec
 * works (a project running parallel loses its throttle state, nothing else).
 */
export function flushCache(): void {
  artisan('cache:clear');
}

/**
 * Runs PHP in the app under test (`artisan tinker`, the code on stdin, so no shell reads it) and returns the last line it
 * printed: for a spec that must read what no API shows, e.g. the outcome of a mail collection. The code `echo`es one
 * line of JSON.
 */
export function artisanEval(php: string): string {
  const [command, ...prefix] = (process.env.E2E_ARTISAN ?? 'ddev artisan').split(/\s+/).filter(Boolean);
  const output = execFileSync(command!, [...prefix, 'tinker'], { cwd: ROOT, input: php, encoding: 'utf8' });
  return output.trim().split('\n').at(-1)!.trim();
}

/** How long `syncMutagen()` waits for `ddev mutagen sync` before it goes on (the sync keeps running in the background). */
export const MUTAGEN_SYNC_TIMEOUT_MS = 60_000;

/**
 * Against DDEV (`E2E_EXEC ?? 'ddev exec'` starts with `ddev`): waits until Mutagen has synced the Mac and the container
 * both ways. Mutagen syncs in the background, seconds late: right after `ddev exec pnpm build:coverage` the Mac may still
 * have the old public/build or none at all (Vite emptied it, the new files are on their way), and the coverage/e2e the
 * Mac writes reaches the container late. Elsewhere (CI, DDEV without Mutagen) it does nothing.
 */
export function syncMutagen(): void {
  if ((process.env.E2E_EXEC ?? 'ddev exec').split(/\s+/).find(Boolean) !== 'ddev') return;
  try {
    execFileSync('ddev', ['mutagen', 'sync'], { cwd: ROOT, stdio: 'ignore', timeout: MUTAGEN_SYNC_TIMEOUT_MS });
  } catch {
    // no Mutagen: the files are there already; a sync that outlasts the timeout is left to finish by itself
  }
}

export type Locale = 'en' | 'de';

const texts: Partial<Record<Locale, Record<string, string>>> = {};

/** The text of `key` in lang/<locale>.json with its `:params` filled in: the specs never copy a text of the UI. */
export function tr(locale: Locale, key: string, params: Record<string, string | number> = {}): string {
  texts[locale] ??= JSON.parse(readFileSync(path.join(ROOT, `lang/${locale}.json`), 'utf8')) as Record<string, string>;
  const text = texts[locale][key];
  if (text === undefined) throw new Error(`lang/${locale}.json has no key "${key}"`);
  return Object.entries(params).reduce((result, [name, value]) => result.replaceAll(`:${name}`, String(value)), text);
}

/**
 * The history (`/history`, before the inbox) says `count` unread notifications in its head, in English; the link of the
 * sidebar stays quiet: its name is the plain "History", without a badge (WEBU-250).
 */
export async function expectHistoryCount(page: Page, count: number, options: { timeout?: number } = {}): Promise<void> {
  const said = count === 0 ? tr('en', 'inbox.all_read') : tr('en', `inbox.unread_count.${count === 1 ? 'one' : 'other'}`, { count });
  await expect(page.getByRole('main').getByRole('status').filter({ hasText: /unread|All read/ })).toHaveText(said, options);
  await expect(page.getByRole('link', { name: tr('en', 'shell.nav.inbox'), exact: true }).filter({ visible: true })).toHaveText(tr('en', 'shell.nav.inbox'));
}

const frameworkTexts: Partial<Record<string, Record<string, string>>> = {};

/** The text of `key` in the framework group lang/<locale>/<group>.php (single-quoted strings, as Laravel writes them). */
export function trFramework(locale: Locale, group: string, key: string): string {
  const file = `lang/${locale}/${group}.php`;
  frameworkTexts[file] ??= Object.fromEntries(
    [...readFileSync(path.join(ROOT, file), 'utf8').matchAll(/'([\w.]+)'\s*=>\s*'((?:[^'\\]|\\.)*)'/g)].map(([, name, text]) => [
      name!,
      text!.replace(/\\(['\\])/g, '$1'),
    ]),
  );
  const text = frameworkTexts[file][key];
  if (text === undefined) throw new Error(`${file} has no key "${key}"`);
  return text;
}

/** DemoSeeder::PASSWORD, E2eSeeder::PASSWORD, E2eSeeder::TOTP_SECRET (database/seeders). */
const DEMO_PASSWORD = 'werkbuch-demo';
const E2E_PASSWORD = 'e2e-password';
const TOTP_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

const VARIANTS = ['desktop-light', 'desktop-dark'];

/** E2eSeeder::recoveryCodes(): eight codes `xxxxxxxxxx-xxxxxxxxxx`, derived from the name of the Playwright project. */
function recoveryCodes(project: string): string[] {
  return Array.from({ length: 8 }, (_, index) => {
    const hash = createHash('sha256').update(`${project}:${index + 1}`).digest('hex');
    return `${hash.slice(0, 10)}-${hash.slice(10, 20)}`;
  });
}

/**
 * The people of database/seeders: the e2e account (org admin), four of the demo team (German profile; Mara is org admin,
 * Theo, Lene and Ida are members; Ida is in WEB, not in the private OPS), and per Playwright
 * project one account to reset the password, one for the password change and the 2FA setup (`security`), one for the
 * change of the own address (`address`) and one with confirmed 2FA (`twoFactor`); every run sets them back.
 */
export const PEOPLE = {
  e2e: { email: 'e2e@example.com', password: E2E_PASSWORD, name: 'Erik Ende' },
  mara: { email: 'mara@feldwerk.example.com', password: DEMO_PASSWORD, name: 'Mara Lindqvist', locale: 'de' as const },
  theo: { email: 'theo@feldwerk.example.com', password: DEMO_PASSWORD, name: 'Theo Okafor', locale: 'de' as const },
  lene: { email: 'lene@feldwerk.example.com', password: DEMO_PASSWORD, name: 'Lene Vogt', locale: 'de' as const },
  ida: { email: 'ida@feldwerk.example.com', password: DEMO_PASSWORD, name: 'Ida Brenner', locale: 'de' as const },
  reset: Object.fromEntries(VARIANTS.map((project) => [project, { email: `reset-${project}@example.com`, password: E2E_PASSWORD }])) as Record<
    string,
    { email: string; password: string }
  >,
  security: Object.fromEntries(VARIANTS.map((project) => [project, { email: `security-${project}@example.com`, password: E2E_PASSWORD }])) as Record<
    string,
    { email: string; password: string }
  >,
  address: Object.fromEntries(VARIANTS.map((project) => [project, { email: `address-${project}@example.com`, password: E2E_PASSWORD }])) as Record<
    string,
    { email: string; password: string }
  >,
  twoFactor: Object.fromEntries(
    VARIANTS.map((project) => [project, { email: `twofactor-${project}@example.com`, password: E2E_PASSWORD, secret: TOTP_SECRET, recoveryCodes: recoveryCodes(project) }]),
  ) as Record<string, { email: string; password: string; secret: string; recoveryCodes: string[] }>,
  /** One inbox per variant for the inbox and live specs (A289): the seeder empties it on every run. */
  inbox: Object.fromEntries(
    VARIANTS.map((project) => [project, { email: `inbox-${project}@example.com`, password: E2E_PASSWORD, name: `Inge Inbox ${project}`, locale: 'en' as const }]),
  ) as Record<string, { email: string; password: string; name: string; locale: 'en' }>,
};

/**
 * Five characters `[A-Z0-9]` from `Date.now()`, the same for the whole run (global setup draws it, the workers inherit
 * it through the environment): makes names and handles unique per run.
 */
export function runId(): string {
  process.env.E2E_RUN_ID ??= Date.now().toString(36).toUpperCase().slice(-5);
  return process.env.E2E_RUN_ID;
}

/** The name of the Playwright project of the running test, e.g. `desktop-light`. */
export function variant(): string {
  return test.info().project.name;
}

/**
 * Waits two animation frames, then says whether `target` is the focused element. Base UI moves the focus one frame late
 * (floating-ui's `enqueueFocus`): into a menu that just opened, and to the first item when the arrows wrap around. Read
 * at once, `document.activeElement` is still the element before, and the next key would skip past the target.
 */
async function focusSettledOn(page: Page, target: Locator): Promise<boolean> {
  // two frames: the first one runs the focus Base UI queued, the second one comes after it
  await page.evaluate(() => new Promise<void>((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve()))));
  return target.evaluate((element) => element === document.activeElement).catch(() => false);
}

/** Presses `key` until `target` has the focus (at most `max` times), checking only once the focus has settled. */
async function pressUntilFocused(page: Page, target: Locator, key: string, max: number): Promise<void> {
  for (let step = 0; step < max; step += 1) {
    if (await focusSettledOn(page, target)) return;
    await page.keyboard.press(key);
  }
  await expect(target).toBeFocused();
}

/** Presses Tab until `target` has the focus (at most `max` times). */
export async function tabTo(page: Page, target: Locator, { max = 40, backwards = false } = {}): Promise<void> {
  await pressUntilFocused(page, target, backwards ? 'Shift+Tab' : 'Tab', max);
}

/** Presses `key` until `target` has the focus, e.g. arrows through a menu. */
export async function arrowTo(page: Page, target: Locator, key = 'ArrowDown', max = 12): Promise<void> {
  await pressUntilFocused(page, target, key, max);
}

const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

/**
 * The code an authenticator app shows for `secret` (Base32) at `at` (RFC 6238: HMAC-SHA-1, 30 seconds, six digits), e.g.
 * for the two-factor accounts of the seeder (`PEOPLE.twoFactor[…].secret`).
 */
export function totp(secret: string, at = Date.now()): string {
  const bits = [...secret.replace(/=+$/, '').toUpperCase()]
    .map((char) => {
      const value = BASE32.indexOf(char);
      if (value < 0) throw new Error(`"${char}" is no Base32 character`);
      return value.toString(2).padStart(5, '0');
    })
    .join('');
  const key = Buffer.from((bits.match(/.{8}/g) ?? []).map((byte) => parseInt(byte, 2)));
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(at / 30_000)));
  const hmac = createHmac('sha1', key).update(counter).digest();
  const offset = hmac[hmac.length - 1]! & 0x0f;
  return String((hmac.readUInt32BE(offset) & 0x7fffffff) % 1_000_000).padStart(6, '0');
}

/**
 * Waits until the browser of `page` holds the live channel `channel` (A305): the answer of `/broadcasting/batch` that
 * signs it. With `{ prefix: true }` any channel that starts with `channel`, e.g. `presence-user.` for the own one. An
 * answer whose page was left meanwhile (its body is gone) does not count.
 */
export function channelHeld(page: Page, channel: string, { prefix = false } = {}): Promise<unknown> {
  const named = (name: string) => (prefix ? name.startsWith(channel) : name === channel);
  return page.waitForResponse(async (response) => {
    if (!response.url().endsWith('/broadcasting/batch') || !response.ok()) return false;
    // the answer of a page the browser has left since (the sign-in's dashboard) has no body any more: not this one
    const body = (await response.json().catch(() => null)) as { channels?: Record<string, { auth?: unknown }> } | null;
    const channels = body?.channels ?? {};
    return Object.entries(channels).some(([name, answer]) => named(name) && typeof answer.auth === 'string');
  });
}

/**
 * A browser context of its own, signed in as `person`, with the settings of the running project (address, viewport,
 * language, time zone, color scheme) and the clipboard, and its one page. The first time an account signs in during a
 * run, the cache is emptied first (sign-in is limited per IP); its session is kept in `e2e/.auth/<email>.json`, so later
 * specs use it without signing in again. The page of the sign-in stays the page of the test: closing the only page of a
 * fresh context and opening another can hang in Chromium (`Target.createTarget`). Close the context at the end of the
 * test. What its page reports goes to `accountPageErrors`, which the test's fixture checks like its own page.
 */
export async function signedInContext(
  browser: Browser,
  person: { email: string; password: string; locale?: 'de' | 'en' },
): Promise<{ context: BrowserContext; page: Page }> {
  const { baseURL, ignoreHTTPSErrors, viewport, locale, timezoneId, colorScheme } = test.info().project.use;
  const options = { baseURL, ignoreHTTPSErrors, viewport, locale, timezoneId, colorScheme, permissions: ['clipboard-read', 'clipboard-write'] };
  const file = path.join(ACCOUNT_AUTH_DIR, `${person.email}.json`);
  if (existsSync(file)) {
    const context = await browser.newContext({ ...options, storageState: file });
    const page = await context.newPage();
    watchPageErrors(page, accountPageErrors, person.email);
    return { context, page };
  }

  flushCache();
  // without a state of its own, Playwright hands a new context the one of the project (the e2e person's session)
  const context = await browser.newContext({ ...options, storageState: { cookies: [], origins: [] } });
  const page = await context.newPage();
  watchPageErrors(page, accountPageErrors, person.email);
  await page.goto('/login');
  await login(page, person.email, person.password);
  await expect(page).toHaveURL(/:\/\/[^/]+\/$/);
  // an account in another language than the sign-in page loads the page anew right after the visit: wait for that load,
  // or the test's first `goto` is interrupted by it
  await expect(page.locator('html')).toHaveAttribute('lang', person.locale ?? 'en');
  await context.storageState({ path: file });
  return { context, page };
}

/**
 * The errors the pages of `signedInContext()` reported during the running test, each led by the account
 * (`[<email>] console error: <text> (<url>)`). The fixture `pageErrors` empties the list when a test starts and checks
 * it at its end together with the errors of the test's own page, against the same `allowedErrors`: a page of another
 * person fails the test just like the page of the e2e person.
 */
export const accountPageErrors: string[] = [];

/**
 * The answers the shared DDEV router gave itself with a 502 "Bad Gateway" during the running test, counted by address
 * (Traefik: its connection to the web container broke, the web container never saw the request; its own answers carry
 * `server: nginx`, the router's do not). It happens whenever any DDEV project starts, stops or restarts while a run is
 * going (CLAUDE.md, "Geteilter DDEV-Router"): start nothing else during a run. Not the app's error: the fixture `pageErrors` leaves the browser's note on
 * exactly these out, one note per such answer, and empties the count when a test starts: a 502 of nginx on the same
 * address, then or later, still fails the test.
 */
export const routerBadGateways = new Map<string, number>();

/** Whether `error` is the browser's note on a 502 the shared router made (`routerBadGateways`); each answer counts once. */
export function isRouterBadGateway(error: string): boolean {
  const url = /status of 502 \(\) \((.+)\)$/.exec(error)?.[1];
  const count = url === undefined ? 0 : (routerBadGateways.get(url) ?? 0);
  if (count === 0) return false;
  routerBadGateways.set(url!, count - 1);
  return true;
}

/** Collects what `page` reports into `into`: console errors and uncaught exceptions, led by `[<label>] ` when given. */
export function watchPageErrors(page: Page, into: string[], label?: string): void {
  const lead = label ? `[${label}] ` : '';
  page.on('pageerror', (error) => into.push(`${lead}page error: ${error.message}`));
  page.on('console', (message) => {
    if (message.type() === 'error') into.push(`${lead}console error: ${message.text()} (${message.location().url})`);
  });
  page.on('response', async (response) => {
    if (response.status() !== 502 || response.headers().server !== undefined) return;
    if ((await response.text().catch(() => '')).trim() === 'Bad Gateway') routerBadGateways.set(response.url(), (routerBadGateways.get(response.url()) ?? 0) + 1);
  });
}

/**
 * Presses `mod+<key>` as the app reads it: ⌘ where the page takes itself for a Mac, Ctrl elsewhere. The page decides by
 * its own platform (`lib/platform.ts`), and Playwright's desktop devices pass for Windows even on a Mac, so the host's
 * `ControlOrMeta` can miss.
 */
export async function pressMod(page: Page, key: string): Promise<void> {
  // the page's own `isMac` (lib/platform.ts): the same rule the app reads `mod` with, not a copy of it
  const mac = await page.evaluate(isMac);
  await page.keyboard.press(`${mac ? 'Meta' : 'Control'}+${key}`);
}

/**
 * Signs in on the open sign-in page with the keyboard only: Tab into the address, type, Tab, type, Enter. Returns once
 * the server answered the sign-in: what the caller expects next (the dashboard, an error) waits only for the page.
 */
export async function login(page: Page, email: string, password: string): Promise<void> {
  const emailField = page.locator('input[name="email"]');
  await tabTo(page, emailField);
  await page.keyboard.type(email);
  await page.keyboard.press('Tab');
  await expect(page.locator('input[name="password"]')).toBeFocused();
  await page.keyboard.type(password);
  // the answer takes about 1 s in CI (bcrypt), once 7 s (WEBU-299): more than the 5 s of an expect; 20 s means it hangs
  const answer = page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).pathname === '/login', {
    timeout: 20_000,
  });
  await page.keyboard.press('Enter');
  await answer;
}

const MAILPIT_URL = process.env.MAILPIT_URL ?? 'https://werkbuch.ddev.site:8026';

type MailpitSearch = { messages: { ID: string; Created: string }[] };

/**
 * The mails of Mailpit, over its API. Nothing compares times: the clock of the Mac and the one of the containers may
 * differ, so a mail counts as new when its ID was not there before.
 */
export const mailpit = {
  /** The IDs of every mail to `email` (with `subject`: only those whose subject holds it), newest first. */
  async idsTo(email: string, subject?: string): Promise<string[]> {
    const api = await request.newContext({ baseURL: MAILPIT_URL, ignoreHTTPSErrors: true });
    try {
      const query = `to:"${email}"${subject === undefined ? '' : ` subject:"${subject}"`}`;
      const search = await api.get('/api/v1/search', { params: { query } });
      expect(search.ok(), await search.text()).toBe(true);
      const { messages } = (await search.json()) as MailpitSearch;
      return messages
        .map((message) => ({ id: message.ID, created: new Date(message.Created).getTime() }))
        .sort((a, b) => b.created - a.created)
        .map(({ id }) => id);
    } finally {
      await api.dispose();
    }
  },

  /** The newest mail to `email` (with `subject`: whose subject holds it) whose ID is not in `before` (from `idsTo`), or null. */
  async newTo(email: string, before: readonly string[], subject?: string): Promise<{ html: string; subject: string } | null> {
    const id = (await mailpit.idsTo(email, subject)).find((candidate) => !before.includes(candidate));
    if (id === undefined) return null;
    const api = await request.newContext({ baseURL: MAILPIT_URL, ignoreHTTPSErrors: true });
    try {
      const message = await api.get(`/api/v1/message/${id}`);
      expect(message.ok(), await message.text()).toBe(true);
      const { HTML, Subject } = (await message.json()) as { HTML: string; Subject: string };
      return { html: HTML, subject: Subject };
    } finally {
      await api.dispose();
    }
  },
};

/**
 * The page ends at most 1rem below `last`, the last box of a layout that scrolls in itself (board, table, timeline): only
 * the layout scrolls (WEBU-106, WEBU-154). With `still` the page is no higher than the window, so it has nowhere to scroll.
 */
export async function expectPageEndsWith(page: Page, last: Locator, { still }: { still: boolean }): Promise<void> {
  await expect.poll(() => last.evaluate((element) => document.documentElement.scrollHeight - Math.round(element.getBoundingClientRect().bottom + window.scrollY))).toBeLessThanOrEqual(16);
  if (!still) return;
  expect(await page.evaluate(() => document.documentElement.scrollHeight - document.documentElement.clientHeight)).toBeLessThanOrEqual(0);
}

/** Opens the profile menu of `name` with the keyboard. */
export async function openProfileMenu(page: Page, name: string): Promise<Locator> {
  await tabTo(page, page.getByRole('button', { name, exact: true }));
  await page.keyboard.press('Enter');
  const menu = page.getByRole('menu');
  await expect(menu).toBeVisible();
  return menu;
}

/** Signs out through the profile menu, with the keyboard only. */
export async function signOut(page: Page, locale: Locale, name: string): Promise<void> {
  const menu = await openProfileMenu(page, name);
  await arrowTo(page, menu.getByRole('menuitem', { name: tr(locale, 'shell.profile.logout') }));
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/\/login$/);
}

/**
 * A call of the REST API with the session of the page (the cookies of its context, CSRF token from the cookie), so a
 * spec can set something up as the signed-in person without going through the screens. Sanctum treats the call as
 * coming from the app (stateful) because of the `Referer`.
 */
export async function api(page: Page, method: string, path: string, body?: unknown): Promise<APIResponse> {
  const { url, headers } = await sessionRequest(page, path);
  return page.request.fetch(url, { method, data: body, headers });
}

/** The address and the headers of a request in the page's session: JSON, the CSRF token of its cookie, a `Referer` (Sanctum). */
async function sessionRequest(page: Page, path: string): Promise<{ url: string; headers: Record<string, string> }> {
  const baseURL = test.info().project.use.baseURL!;
  const token = (await page.context().cookies(baseURL)).find((cookie) => cookie.name === 'XSRF-TOKEN');
  return {
    url: new URL(path, baseURL).toString(),
    headers: { Accept: 'application/json', Referer: `${baseURL}/`, ...(token && { 'X-XSRF-TOKEN': decodeURIComponent(token.value) }) },
  };
}

/** Every entry of a catalog (`labels`, `properties` …), following the cursor to the last page, so "not in the list" never passes on a first page. */
export async function allEntries(page: Page, path: string): Promise<Record<string, unknown>[]> {
  const entries: Record<string, unknown>[] = [];
  let cursor: string | null = null;
  do {
    const response = await api(page, 'GET', `/api/v1/${path}?per_page=100${cursor ? `&cursor=${encodeURIComponent(cursor)}` : ''}`);
    expect(response.status(), await response.text()).toBe(200);
    const body = (await response.json()) as { data: Record<string, unknown>[]; meta: { next_cursor: string | null } };
    entries.push(...body.data);
    cursor = body.meta.next_cursor;
  } while (cursor !== null);
  return entries;
}

/** Deletes the entries of a catalog whose name (or label) starts with `prefix`, whatever a spec left (cleanup in `finally`). */
export async function removeCatalogEntries(page: Page, path: string, field: 'name' | 'label', prefix: string): Promise<void> {
  for (const entry of (await allEntries(page, path)).filter((item) => String(item[field]).startsWith(prefix))) {
    const removed = await api(page, 'DELETE', `/api/v1/${path}/${String(entry.id)}`);
    // 200 with what happened (labels, types …), 204 without (workflows)
    expect([200, 204], await removed.text()).toContain(removed.status());
  }
}

/** A short code per Playwright project: keeps the identifiers of `createE2eProject()` within ten characters. */
const VARIANT_CODE: Record<string, string> = { 'desktop-light': 'A', 'desktop-dark': 'B' };

/** Makes sure the context of the page has the CSRF cookie `api()` reads: a spec that has not loaded a page yet starts without it. */
async function ensureCsrfCookie(page: Page): Promise<void> {
  const baseURL = test.info().project.use.baseURL!;
  if ((await page.context().cookies(baseURL)).some((cookie) => cookie.name === 'XSRF-TOKEN')) return;
  const response = await page.request.get(new URL('/sanctum/csrf-cookie', baseURL).toString(), { headers: { Referer: `${baseURL}/` } });
  expect(response.status(), await response.text()).toBe(204);
}

/** The id of the catalog entry named `name` (`workflows`, `work-item-types`), failing with the names there are. */
async function catalogId(page: Page, path: string, name: string): Promise<string> {
  const entries = await allEntries(page, path);
  const entry = entries.find((item) => item.name === name);
  if (!entry) throw new Error(`No entry "${name}" in ${path}; there are ${entries.map((item) => String(item.name)).join(', ')}`);
  return String(entry.id);
}

/** How many identifiers createE2eProject tries for one name before it gives up. */
const MAX_IDENTIFIER_ATTEMPTS = 10;

/**
 * The identifier of the `attempt`-th try for a project name: `E<run><variant>` and three Base36 characters of a hash of
 * the name, the repetition and retry of the test, and the attempt. Ten characters at most, a letter first.
 */
export function e2eIdentifier(name: string, attempt: number): string {
  // a deleted project keeps its identifier until PurgeProject ran on the queue `bulk`: each run of a test needs its own
  const { repeatEachIndex, retry } = test.info();
  const hash = createHash('sha1').update(`${name}#${repeatEachIndex}.${retry}#${attempt}`).digest('hex').slice(0, 8);
  return `E${runId()}${VARIANT_CODE[variant()]}${parseInt(hash, 16).toString(36).toUpperCase().slice(-3).padStart(3, '0')}`;
}

/**
 * Creates a project for a spec over the API, as the signed-in person: named `name` (start it with `E2E `, the e2e seeder
 * removes those projects before the next run), with an identifier of its own `E<run><variant><name hash>` (nine or ten
 * characters); it tries the next identifier while the one before is taken: three characters of a hash collide now and
 * then within a run and variant. The default workflow and every active type unless `options.workflow` (the name of a
 * workflow) and `options.types` (type names, the first is the default type) say otherwise; `options.visibility` is sent
 * only when set (the API creates public projects by default). Answers its id and identifier; clean up with
 * `removeE2eProject()` in a `finally`.
 */
export async function createE2eProject(
  page: Page,
  name: string,
  options: { workflow?: string; types?: string[]; visibility?: 'public' | 'private' } = {},
): Promise<{ id: string; identifier: string }> {
  // only `E2E …` projects are cleaned up after an aborted run (E2eSeeder)
  if (!name.startsWith('E2E ')) throw new Error(`createE2eProject: "${name}" does not start with "E2E "`);
  await ensureCsrfCookie(page);
  const types = options.types && (await Promise.all(options.types.map((type) => catalogId(page, 'work-item-types', type))));
  const workflowId = options.workflow && (await catalogId(page, 'workflows', options.workflow));
  for (let attempt = 0; attempt < MAX_IDENTIFIER_ATTEMPTS; attempt++) {
    const response = await api(page, 'POST', '/api/v1/projects', {
      name,
      identifier: e2eIdentifier(name, attempt),
      ...(workflowId && { workflow_id: workflowId }),
      ...(types && { enabled_type_ids: types, default_type_id: types[0] }),
      ...(options.visibility && { visibility: options.visibility }),
    });
    if (response.status() === 422) {
      const body = (await response.json()) as { errors?: Record<string, unknown> };
      if (body.errors?.identifier) continue;
      expect(response.status(), JSON.stringify(body)).toBe(201);
    }
    expect(response.status(), await response.text()).toBe(201);
    const { data } = (await response.json()) as { data: { id: string; identifier: string } };
    return { id: data.id, identifier: data.identifier };
  }
  throw new Error(`createE2eProject: no free identifier for "${name}" after ${MAX_IDENTIFIER_ATTEMPTS} tries`);
}

/**
 * Creates a work item over the API (`POST /api/v1/work-items`, the fields of its input: `project_id`, `type_id`, `title`,
 * `description`, `assignee_id`, `priority`, `label_ids`, `start_date`, `due_date`, `parent_id`, `values`, `state_id`);
 * answers its id and key.
 */
export async function createItem(page: Page, input: Record<string, unknown>): Promise<{ id: string; key: string }> {
  await ensureCsrfCookie(page);
  const response = await api(page, 'POST', '/api/v1/work-items', input);
  expect(response.status(), await response.text()).toBe(201);
  const { data } = (await response.json()) as { data: { id: string; key: string } };
  return { id: data.id, key: data.key };
}

/**
 * Creates a page in the wiki of a project of a spec over the API (`POST /api/v1/projects/{id}/pages`), as the
 * signed-in person: at the end of the top level, or of the children of `parent_id`; `content_json` is Tiptap JSON. Answers
 * its id; the page goes with its project (`removeE2eProject()`).
 */
export async function createE2ePage(
  page: Page,
  projectId: string,
  input: { title: string; parent_id?: string | null; content_json?: Record<string, unknown> | null },
): Promise<{ id: string }> {
  await ensureCsrfCookie(page);
  const response = await api(page, 'POST', `/api/v1/projects/${projectId}/pages`, input);
  expect(response.status(), await response.text()).toBe(201);
  const { data } = (await response.json()) as { data: { id: string } };
  return { id: data.id };
}

/**
 * Creates a template of a spec over the API (`POST /api/v1/projects/{id}/templates`), in a project of the spec; it goes
 * with the project. The payload holds the title (placeholders allowed) and what the spec names; the type is the
 * project's default without one; `schedule` is the REST input of a schedule (none without).
 */
export async function createE2eTemplate(
  page: Page,
  projectId: string,
  input: { name: string; title: string; schedule?: Record<string, unknown> | null; type?: string; assignee_id?: string | null; description_json?: Record<string, unknown> | null },
): Promise<{ id: string }> {
  await ensureCsrfCookie(page);
  const response = await api(page, 'POST', `/api/v1/projects/${projectId}/templates`, {
    name: input.name,
    payload: {
      type_id: input.type ?? null,
      title: input.title,
      description_json: input.description_json ?? null,
      priority: 'none',
      assignee_id: input.assignee_id ?? null,
      label_ids: [],
      values: {},
      parent_id: null,
      start_offset_days: null,
      due_offset_days: null,
    },
    schedule: input.schedule ?? null,
  });
  expect(response.status(), await response.text()).toBe(201);
  const { data } = (await response.json()) as { data: { id: string } };
  return { id: data.id };
}

/**
 * Makes a template of a spec due on the server (K10; the clock of the server cannot be set in e2e): every day at 00:00
 * from a week ago in the zone of the organisation, counted from two days ago (`schedule_from` and `last_run_at`), so its
 * due term is today 00:00 there, before now whatever the clocks of Mac and container say; `next_run_at` a minute ago.
 * Its `updated_at` stays (the mark of the version an open editor saves on). Run it with
 * `artisan('app:run-templates', '--now', `--template=${id}`)`; the DDEV scheduler may take it first, so a spec checks
 * the item, never the output of the command (K9).
 */
export function makeTemplateDue(id: string): void {
  if (!/^[0-9a-z]{26}$/i.test(id)) throw new Error(`No template id: ${id}`);
  const php = [
    `$template = App\\Models\\Template::query()->findOrFail('${id.toLowerCase()}');`,
    `$start = now()->setTimezone(App\\Models\\Organization::current()->timezone)->subDays(7)->format('Y-m-d');`,
    `$schedule = App\\Domain\\Schedule\\Schedule::parse(['frequency' => 'daily', 'interval' => 1, 'time' => '00:00', 'starts_on' => $start, 'ends' => ['type' => 'never']]);`,
    `$template->timestamps = false;`,
    `$template->forceFill(['schedule' => $schedule->toArray(), 'schedule_from' => now()->subDays(2), 'last_run_at' => now()->subDays(2), 'next_run_at' => now()->subMinute()])->save();`,
    `echo json_encode(['next_run_at' => $template->next_run_at?->toJSON()]), PHP_EOL;`,
  ].join('\n');
  const { next_run_at } = JSON.parse(artisanEval(php)) as { next_run_at: string | null };
  if (next_run_at === null) throw new Error(`Template ${id} is not due.`);
}

/**
 * Deletes a project of a spec with its items (cleanup in `finally`): the answer is 202, the purge runs in the queue; a
 * project that is gone already (404) is fine. The page leaves the app for the delete and comes back on `/views`
 * afterwards: a page that shows the project, or only joins its live channel, would load it once more while the delete
 * is on its way (a live message of something else, the join of a list from just before) and get a 404 or a refused
 * channel (403) for it; the page that comes back never sees the project.
 */
export async function removeE2eProject(page: Page, identifier: string): Promise<void> {
  await ensureCsrfCookie(page);
  const inApp = !page.isClosed() && page.url().startsWith(test.info().project.use.baseURL!);
  if (inApp) await page.goto('about:blank');
  const response = await api(page, 'DELETE', `/api/v1/projects/${identifier}`);
  expect([202, 404], await response.text()).toContain(response.status());
  if (inApp) await page.goto('/views');
}

/**
 * Saves a view for a spec over the API, as the signed-in person: named `E2E <variant> <run> <name>` (the e2e seeder
 * removes those views before the next run), with the filter and display given, else none and a list grouped by
 * status. Answers its id; clean up with `removeE2eView()` in a `finally`.
 */
export async function createE2eView(
  page: Page,
  input: { name: string; filter?: { version: 1; conditions: readonly unknown[] }; display?: Record<string, unknown> },
): Promise<{ id: string }> {
  await ensureCsrfCookie(page);
  const response = await api(page, 'POST', '/api/v1/views', {
    name: `E2E ${variant()} ${runId()} ${input.name}`.slice(0, 60),
    icon: 'list-todo',
    filter: input.filter ?? { version: 1, conditions: [] },
    display: input.display ?? { group_by: 'state', sort: { field: 'rank', direction: 'asc' }, fields: ['key', 'state', 'priority'], show_sub_items: true },
  });
  expect(response.status(), await response.text()).toBe(201);
  const { data } = (await response.json()) as { data: { id: string } };
  return { id: data.id };
}

/** Deletes a view of a spec (cleanup in `finally`): 204, or 404 for one that is gone already. */
export async function removeE2eView(page: Page, id: string): Promise<void> {
  await ensureCsrfCookie(page);
  const response = await api(page, 'DELETE', `/api/v1/views/${id}`);
  expect([204, 404], await response.text()).toContain(response.status());
}

/**
 * Creates a webhook of the organization (or of a project, or of what a bot sees) per API for a spec: the name is
 * `E2E <variant> <runId> <name>` (the seeder removes those webhooks before the next run) and the secret is in the answer
 * of creating only, so it comes back with the id. Clean up with `removeE2eWebhook()` in a `finally`.
 */
export async function createE2eWebhook(
  page: Page,
  input: { name: string; url: string; events: readonly string[]; project_id?: string; bot_id?: string },
): Promise<{ id: string; secret: string }> {
  await ensureCsrfCookie(page);
  const response = await api(page, 'POST', '/api/v1/webhooks', {
    name: `E2E ${variant()} ${runId()} ${input.name}`.slice(0, 120),
    url: input.url,
    events: input.events,
    project_id: input.project_id ?? null,
    bot_id: input.bot_id ?? null,
    active: true,
  });
  expect(response.status(), await response.text()).toBe(201);
  const body = (await response.json()) as { data: { id: string }; secret: string };
  return { id: body.data.id, secret: body.secret };
}

/** Deletes a webhook of a spec (cleanup in `finally`): 204, or 404 for one that is gone already. */
export async function removeE2eWebhook(page: Page, id: string): Promise<void> {
  await ensureCsrfCookie(page);
  const response = await api(page, 'DELETE', `/api/v1/webhooks/${id}`);
  expect([204, 404], await response.text()).toContain(response.status());
}

/** The sidebar, the navigation of the app. */
export function openNavigation(page: Page, locale: Locale): Locator {
  return page.getByRole('navigation', { name: tr(locale, 'shell.sidebar.label') });
}

/**
 * Creates a project with the keyboard only: "Create project" in the sidebar, the name, the identifier the dialog
 * suggests, the default workflow and the active types it preselects, ⌘↵. Answers the identifier. Name it `E2E …`: the
 * e2e seeder removes those projects before every run.
 */
export async function createProjectFromSidebar(page: Page, name: string): Promise<string> {
  const navigation = openNavigation(page, 'en');
  await tabTo(page, navigation.getByRole('link', { name: tr('en', 'shell.nav.create_project') }));
  await page.keyboard.press('Enter');

  const dialog = page.getByRole('dialog', { name: tr('en', 'projects.create.title') });
  await expect(dialog).toBeVisible();
  // the address asked for the dialog once and keeps nothing of it
  await expect(page).toHaveURL(/\/projects$/);
  // the form waits for the workflows and types, then the name takes the focus
  await expect(dialog.getByRole('combobox', { name: new RegExp(`^${tr('en', 'projects.create.workflow')}`) })).toBeVisible();
  const nameField = dialog.getByRole('textbox', { name: tr('en', 'projects.create.name') });
  await expect(nameField).toBeFocused();
  await page.keyboard.type(name);
  const identifier = await dialog.getByRole('textbox', { name: tr('en', 'projects.create.identifier') }).inputValue();
  expect(identifier, 'the suggestion of the dialog').toMatch(/^[A-Z][A-Z0-9]{1,9}$/);
  await expect(dialog.getByText(tr('en', 'projects.create.identifier_suggested'), { exact: false })).toBeVisible();

  await pressMod(page, 'Enter');
  await expect(page.getByText(tr('en', 'projects.created', { identifier }))).toBeVisible();
  await expect(dialog).toBeHidden();
  await expect(page.getByRole('list', { name: tr('en', 'projects.list_label') }).getByRole('listitem').filter({ hasText: name })).toBeVisible();
  return identifier;
}

/**
 * A word of eight lowercase letters that is the same for every item of this run and variant (the variants share one
 * search index): derived from `sha1(runId:variant)`, digits mapped to letters so Meilisearch reads it as one word.
 */
export function searchToken(): string {
  const hex = createHash('sha1').update(`${runId()}:${variant()}`).digest('hex').slice(0, 8);
  return hex.replace(/[0-9]/g, (digit) => 'ghijklmnop'[Number(digit)]);
}

export type SearchData = {
  items: { id: string; key: string; title: string }[];
  pages: { id: string; project_id: string; title: string }[];
  projects: { id: string; identifier: string }[];
  people: { id: string }[];
  views: { id: string }[];
  key_match: string | null;
};

/** Asks `GET /api/v1/search?q=` every 250 ms until `found` holds (the index follows the queue); fails with the last answer. */
export async function waitForSearch(page: Page, q: string, found: (data: SearchData) => boolean, timeout = 20_000): Promise<SearchData> {
  const until = Date.now() + timeout;
  let last: SearchData | string = 'no answer';
  for (;;) {
    const response = await api(page, 'GET', `/api/v1/search?q=${encodeURIComponent(q)}`);
    if (response.status() === 200) {
      const body = (await response.json()) as { data: SearchData };
      last = body.data;
      if (found(last)) return last;
    } else {
      last = `${response.status()} ${await response.text()}`;
    }
    if (Date.now() > until) throw new Error(`waitForSearch "${q}" found nothing after ${timeout} ms: ${JSON.stringify(last)}`);
    await page.waitForTimeout(250);
  }
}

/** A notification as `GET /api/v1/notifications` gives it (the fields the specs read). */
export type StoredNotification = {
  id: string;
  event: string;
  work_item_id: string | null;
  project_id: string | null;
  actor_id: string | null;
  data: Record<string, unknown>;
  read_at: string | null;
  mailed_at: string | null;
};

/**
 * Asks `GET /api/v1/notifications` of the signed-in person of `page` every 250 ms until one of the newest 100 matches
 * `found` (notifications follow the queue `notifications`, which locally waits behind `default` and `live`: 90 s like the
 * acceptance specs) and returns it; fails with the last answer.
 */
export async function waitForNotification(page: Page, found: (notification: StoredNotification) => boolean, timeout = 90_000): Promise<StoredNotification> {
  const until = Date.now() + timeout;
  let last: StoredNotification[] | string = 'no answer';
  for (;;) {
    const response = await api(page, 'GET', '/api/v1/notifications?per_page=100');
    if (response.status() === 200) {
      last = ((await response.json()) as { data: StoredNotification[] }).data;
      const match = last.find(found);
      if (match) return match;
    } else {
      last = `${response.status()} ${await response.text()}`;
    }
    if (Date.now() > until) throw new Error(`waitForNotification found nothing after ${timeout} ms: ${JSON.stringify(last)}`);
    await page.waitForTimeout(250);
  }
}

/** A file a spec hands to the page or the API: its name, type and content. */
export type TestFile = { name: string; type: string; bytes: Buffer };

/** A PNG of `width` × `height` pixels in memory (RGB, a colour that changes along the rows), e.g. for `pasteFile()`. */
export function pngBytes(width: number, height: number): Buffer {
  const chunk = (type: string, data: Buffer) => {
    const length = Buffer.alloc(4);
    length.writeUInt32BE(data.length);
    const body = Buffer.concat([Buffer.from(type, 'ascii'), data]);
    const crc = Buffer.alloc(4);
    crc.writeUInt32BE(crc32(body));
    return Buffer.concat([length, body, crc]);
  };
  const header = Buffer.alloc(13);
  header.writeUInt32BE(width, 0);
  header.writeUInt32BE(height, 4);
  // eight bits per channel, colour type 2 (RGB), no interlace
  header.set([8, 2, 0, 0, 0], 8);
  // every row starts with filter byte 0
  const rows = Buffer.alloc(height * (width * 3 + 1));
  for (let y = 0; y < height; y += 1) {
    const start = y * (width * 3 + 1);
    for (let x = 0; x < width; x += 1) rows.set([40, (y * 255) / Math.max(height - 1, 1), 160], start + 1 + x * 3);
  }
  return Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), chunk('IHDR', header), chunk('IDAT', deflateSync(rows)), chunk('IEND', Buffer.alloc(0))]);
}

/**
 * Pastes `file` into `target` (an editor) as a browser does: a `paste` event whose clipboard holds the file and, with
 * `html`, that HTML as well (Chrome's "Copy image" brings `<img src>` along with the picture). jsdom knows no
 * ClipboardEvent, so pasting is only checked in Playwright.
 */
export async function pasteFile(target: Locator, file: TestFile & { html?: string }): Promise<void> {
  await target.evaluate(
    (element, { name, type, base64, html }) => {
      const data = new DataTransfer();
      data.items.add(new File([Uint8Array.from(atob(base64), (char) => char.charCodeAt(0))], name, { type }));
      if (html !== undefined) data.setData('text/html', html);
      element.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
    },
    { name: file.name, type: file.type, base64: file.bytes.toString('base64'), html: file.html },
  );
}

/**
 * Uploads `file` into a project over the API (`POST /api/v1/attachments`, multipart) with the session of the page:
 * `inline` for a text (it belongs to nobody until a text names it), `file` for the file list of `itemId`. Answers the
 * attachment's id.
 */
export async function uploadViaApi(page: Page, projectId: string, file: TestFile, kind: 'inline' | 'file' = 'inline', itemId?: string): Promise<{ id: string }> {
  await ensureCsrfCookie(page);
  const { url, headers } = await sessionRequest(page, '/api/v1/attachments');
  const response = await page.request.fetch(url, {
    method: 'POST',
    multipart: {
      project_id: projectId,
      kind,
      ...(itemId && { work_item_id: itemId }),
      file: { name: file.name, mimeType: file.type, buffer: file.bytes },
    },
    headers,
  });
  expect(response.status(), await response.text()).toBe(201);
  const { data } = (await response.json()) as { data: { id: string } };
  return { id: data.id };
}

/**
 * What the machine does with a code of "Runner verbinden" (`werkbuch-runner login`, spec 6.2): it redeems the code over
 * the runner protocol (no session, the version and protocol in headers) and gets a runner of that name (`-2`, … when an
 * active runner has it). The name is `E2E <variant> <run> <name>`; the E2eSeeder revokes what an aborted run left.
 */
export async function redeemRunnerCode(page: Page, code: string, name: string): Promise<{ id: string; name: string }> {
  return (await pairRunner(page, code, name)).runner;
}

/** The runner protocol the false runners speak: the one of the server, `RunnerProtocolPinTest` holds it equal. */
const RUNNER_PROTOCOL = 3;

/** Redeems a code like `redeemRunnerCode` and keeps the token of the runner, for a false runner of a spec. */
async function pairRunner(page: Page, code: string, name: string): Promise<{ runner: { id: string; name: string }; token: string }> {
  const response = await page.request.post(new URL('/api/runner/pair', test.info().project.use.baseURL!).toString(), {
    data: { code, name: `E2E ${variant()} ${runId()} ${name}`.slice(0, 60), os: 'linux', arch: 'arm64', version: '0.4.0' },
    headers: { Accept: 'application/json', 'X-Werkbuch-Runner-Version': '0.4.0', 'X-Werkbuch-Protocol': String(RUNNER_PROTOCOL) },
  });
  expect(response.status(), await response.text()).toBe(201);
  return (await response.json()) as { runner: { id: string; name: string }; token: string };
}

/** A run as the runner protocol hands it out: what a false runner needs of it. */
export type ClaimedRun = { id: string; attempt: number; type: string; item: { id: string; key: string } | null };

/**
 * A false runner of a spec (WEBU-28): paired like a machine, it speaks the runner protocol (`/api/runner/*`, spec 6.4)
 * with its token and reports Claude Code installed and signed in. `claim` asks until it gets a run of the item (or
 * fails after `timeout`); `events` sends lines of the log, `heartbeat` answers whether werkbuch wants the run canceled,
 * `result` ends it. Revoke it in `finally` (`removeE2eRunner`).
 */
export async function createE2eFakeRunner(page: Page, name: string) {
  await ensureCsrfCookie(page);
  const pairing = await api(page, 'POST', '/api/v1/runner-pairings');
  expect(pairing.status(), await pairing.text()).toBe(201);
  const { data } = (await pairing.json()) as { data: { code: string } };
  const { runner, token } = await pairRunner(page, data.code, name);
  const base = test.info().project.use.baseURL!;
  const headers = { Accept: 'application/json', Authorization: `Bearer ${token}`, 'X-Werkbuch-Runner-Version': '0.4.0', 'X-Werkbuch-Protocol': String(RUNNER_PROTOCOL) };
  const call = async (path: string, body: unknown) => {
    const response = await page.request.post(new URL(`/api/runner/${path}`, base).toString(), { data: body, headers });
    expect(response.status(), await response.text()).toBe(200);
    return response.json();
  };
  const clis = [{ cli: 'claude', installed: true, version: '2.4.1', logged_in: true, path: '/usr/local/bin/claude' }];
  return {
    ...runner,
    async claim(itemId: string, timeout = 60_000): Promise<ClaimedRun> {
      let run: ClaimedRun | null = null;
      await expect
        .poll(
          async () => {
            run = ((await call('claim', { clis })) as { run: ClaimedRun | null }).run;
            return run?.item?.id ?? null;
          },
          { timeout, intervals: [500] },
        )
        .toBe(itemId);
      return run!;
    },
    events: (run: ClaimedRun, lines: { kind: 'system' | 'text' | 'tool' | 'result' | 'error'; text: string }[]) => call(`runs/${run.id}/events`, { attempt: run.attempt, events: lines }),
    heartbeat: async (run: ClaimedRun) => ((await call(`runs/${run.id}/heartbeat`, { attempt: run.attempt, clis })) as { cancel: boolean }).cancel,
    result: (run: ClaimedRun, status: 'succeeded' | 'failed' | 'canceled', summary: string | null = null) => call(`runs/${run.id}/result`, { attempt: run.attempt, status, summary }),
  };
}

/** A runner for a spec, connected before its first key: a code in the session, redeemed like the machine does. */
export async function createE2eRunner(page: Page, name: string): Promise<{ id: string; name: string }> {
  await ensureCsrfCookie(page);
  const response = await api(page, 'POST', '/api/v1/runner-pairings');
  expect(response.status(), await response.text()).toBe(201);
  const { data } = (await response.json()) as { data: { code: string } };
  return redeemRunnerCode(page, data.code, name);
}

/** Revokes a runner of a spec (cleanup in `finally`): 200, or 404 for one that is revoked already. */
export async function removeE2eRunner(page: Page, id: string): Promise<void> {
  await ensureCsrfCookie(page);
  const response = await api(page, 'DELETE', `/api/v1/runners/${id}`);
  expect([200, 404], await response.text()).toContain(response.status());
}

/** The bot of a kind of spec and this Playwright project that works as the agent: made once, found by its handle afterwards. */
async function agentBot(page: Page, kind: string): Promise<{ id: string; name: string }> {
  const me = (await (await api(page, 'GET', '/api/v1/me')).json()) as { data: { id: string } };
  const handle = `e2e-${kind}-${variant()}`;
  const name = `E2E ${variant()} ${kind[0]!.toUpperCase()}${kind.slice(1)}`;
  let bot = (await allEntries(page, 'bots')).find((entry) => entry.handle === handle) as { id: string; disabled_at: string | null } | undefined;
  if (!bot) {
    const created = await api(page, 'POST', '/api/v1/bots', { name, handle, description: '', owner_id: me.data.id });
    expect(created.status(), await created.text()).toBe(201);
    bot = ((await created.json()) as { data: { id: string; disabled_at: null } }).data;
  }
  if (bot.disabled_at !== null) {
    const reactivated = await api(page, 'POST', `/api/v1/users/${bot.id}/reactivate`);
    expect(reactivated.status(), await reactivated.text()).toBeLessThan(300);
  }
  return { id: bot.id, name };
}

/** The agent of the bot: on with only this runner, or off again. */
async function setAgent(page: Page, botId: string, runnerIds: string[] | null): Promise<void> {
  const saved = await api(page, 'PUT', `/api/v1/bots/${botId}/agent`, { enabled: runnerIds !== null, runner_ids: runnerIds ?? [], cli: 'claude', model: 'sonnet', models: {} });
  expect(saved.status(), await saved.text()).toBe(200);
}

/**
 * The manager of the dashboard (WEBU-261): the bot `e2e-manager-<variant>` with the role (its agent off, no runner
 * takes its rounds), the rounds before moved an hour back and its last one finished just now, so the next one comes
 * after the interval. `queueRound` queues the next one at once and gives a client with the token of that round;
 * `cleanup` cancels the rounds and makes the bot a developer again.
 */
export async function createE2eManager(page: Page) {
  const bot = await agentBot(page, 'manager');
  const agent = { enabled: false, runner_ids: [], cli: 'claude', model: 'sonnet', models: {} };
  const saved = await api(page, 'PUT', `/api/v1/bots/${bot.id}/agent`, { ...agent, role: 'manager' });
  expect(saved.status(), await saved.text()).toBe(200);
  const rounds = "App\\Models\\AgentRun::query()->where('type', 'manage')";
  const cancel = `${rounds}->whereIn('status', ['queued', 'waiting', 'running', 'canceling'])->update(['status' => 'canceled', 'finished_at' => now()]);`;
  const queue = [`${rounds}->update(['created_at' => now()->subHour()]);`, "$round = App\\Actions\\Manager\\QueueManagerRound::run(App\\Support\\Actor::system(App\\Models\\User::defaultBot(), 'e2e')) ?? App\\Support\\ManagerRounds::current();"];
  expect(artisanEval([cancel, ...queue, "$round->forceFill(['status' => 'succeeded', 'finished_at' => now(), 'created_at' => now()])->save();", "echo 'ok', PHP_EOL;"].join('\n'))).toBe('ok');
  return {
    ...bot,
    async queueRound(): Promise<APIRequestContext> {
      const token = artisanEval([...queue, 'echo App\\Support\\RunTokens::issue($round), PHP_EOL;'].join('\n'));
      return request.newContext({ baseURL: test.info().project.use.baseURL, ignoreHTTPSErrors: true, extraHTTPHeaders: { Accept: 'application/json', Authorization: `Bearer ${token}` } });
    },
    async cleanup(): Promise<void> {
      expect(artisanEval([cancel, "echo 'ok', PHP_EOL;"].join('\n'))).toBe('ok');
      const developer = await api(page, 'PUT', `/api/v1/bots/${bot.id}/agent`, { ...agent, role: 'developer' });
      expect(developer.status(), await developer.text()).toBe(200);
      await api(page, 'PATCH', `/api/v1/users/${bot.id}`, { wakes_agents: false });
    },
  };
}

/**
 * What a test of the runs needs before its first key: a workflow `E2E …` with the four steps of the agents, a project
 * with it, the bot of this project as its member and agent with only the false runner in its pool, and an item of the
 * project (`beforeAssign` writes what should be older than the first run). One bot per kind of spec (`bot`, by default
 * `runs`: `e2e-runs-<variant>`), so specs that run side by side never share the pool of one agent. `cleanup` sets the agent back to off, revokes the runner and takes project and workflow away.
 */
export async function createE2eAgentWorld(
  page: Page,
  what: string,
  { bot: kind = 'runs', beforeAssign }: { bot?: string; beforeAssign?: (item: { id: string; key: string }) => Promise<void> } = {},
) {
  await page.goto('/');
  const name = `E2E ${variant()} ${runId()} ${what}`;
  const workflow = await api(page, 'POST', '/api/v1/workflows', {
    name,
    description: '',
    is_default: false,
    is_free: true,
    initial_state_id: 'a',
    states: [
      { id: 'a', name: 'Open', icon: 'circle', category: 'unstarted', position: 0 },
      { id: 'b', name: 'Doing', icon: 'half', category: 'started', position: 1 },
      { id: 'c', name: 'In review', icon: 'three-quarter', category: 'started', position: 2 },
      { id: 'd', name: 'Done', icon: 'check', category: 'completed', position: 3 },
    ],
    transitions: [],
    agent_states: { working: 'b', review: 'c', merged: 'd' },
  });
  expect(workflow.status(), await workflow.text()).toBe(201);
  const workflowId = ((await workflow.json()) as { data: { id: string } }).data.id;
  const project = await createE2eProject(page, `E2E ${variant()} ${runId()} Agent ${what}`, { workflow: name });
  const bot = await agentBot(page, kind);
  const runner = await createE2eFakeRunner(page, what);
  const member = await api(page, 'POST', `/api/v1/projects/${project.id}/members`, { user_id: bot.id, role: 'member' });
  expect(member.status(), await member.text()).toBe(201);
  await setAgent(page, bot.id, [runner.id]);
  const item = await createItem(page, { project_id: project.id, title: `E2E ${variant()} ${runId()} Cookie banner` });
  await beforeAssign?.(item);
  // assigned to the agent: werkbuch queues a task
  const assigned = await api(page, 'PATCH', `/api/v1/work-items/${item.id}`, { assignee_id: bot.id });
  expect(assigned.status(), await assigned.text()).toBe(200);
  const cleanup = async () => {
    await setAgent(page, bot.id, null);
    await removeE2eRunner(page, runner.id);
    await removeE2eProject(page, project.identifier);
    // a project being deleted still holds its workflow until it is purged: the E2eSeeder takes it away then
    const removed = await api(page, 'DELETE', `/api/v1/workflows/${workflowId}`);
    expect([204, 404, 409], await removed.text()).toContain(removed.status());
  };
  return { bot, runner, item, cleanup };
}

/** A run of an agent on a runner of a spec: running since now, or waiting for it (offline). */
export type E2eRunnerRun = { itemId: string; status: 'running' | 'waiting' };

/**
 * A runner of a spec written straight into the database (`artisan tinker`), for what no protocol call of a spec makes
 * quickly: a report (load, CLIs, equipment with a second way into werkbuch), offline for ten minutes (less than the 30
 * after which its strands move), and runs of Kira on items of the spec. No pairing, so no throttle `runner-pair`. The
 * name is `E2E <variant> <run> <name>`; revoke it in `finally` (`removeE2eRunner`), the E2eSeeder revokes what is left.
 */
export function createE2eRunnerRow(name: string, { online = true, runs = [] }: { online?: boolean; runs?: E2eRunnerRun[] } = {}): { id: string; name: string } {
  const payload = {
    name: `E2E ${variant()} ${runId()} ${name}`.slice(0, 60),
    email: PEOPLE.e2e.email,
    online,
    runs,
  };
  const json = JSON.stringify(payload).replace(/\\/g, '\\\\').replace(/'/g, "\\'");
  const id = artisanEval(
    [
      `$p = json_decode('${json}', true);`,
      "$erik = App\\Models\\User::query()->where('email', $p['email'])->value('id');",
      "$kira = App\\Models\\User::query()->where('handle', 'kira')->value('id');",
      '$runner = App\\Models\\Runner::query()->create([',
      "  'name' => $p['name'], 'token_hash' => App\\Models\\Runner::hashToken(App\\Models\\Runner::newToken()),",
      `  'os' => 'darwin', 'arch' => 'arm64', 'version' => '0.4.0', 'protocol' => ${RUNNER_PROTOCOL}, 'slots_total' => 2, 'slots_per_repo' => 1, 'slots_light' => 2,`,
      "  'load' => ['cpu' => 42, 'gpu' => 95, 'ram_used' => 12.5, 'ram_total' => 16, 'disk_free' => 200, 'disk_total' => 500],",
      "  'clis' => [['cli' => 'claude', 'installed' => true, 'version' => '2.4.1', 'logged_in' => true, 'path' => '/usr/local/bin/claude'], ['cli' => 'codex', 'installed' => true, 'version' => null, 'logged_in' => false, 'path' => '/usr/local/bin/codex']],",
      "  'equipment' => ['mcp_servers' => ['context7'], 'skills' => ['tdd', 'review'], 'plugins' => ['superpowers'], 'werkbuch_access' => ['werkbuch-prod']],",
      "  'last_seen_at' => $p['online'] ? now() : now()->subMinutes(10), 'created_by' => $erik,",
      ']);',
      "foreach ($p['runs'] as $run) {",
      "  $item = App\\Models\\WorkItem::query()->findOrFail($run['itemId']);",
      "  $running = $run['status'] === 'running';",
      '  App\\Models\\AgentRun::query()->create([',
      "    'type' => 'work', 'causes' => [['kind' => 'assigned']], 'status' => $run['status'], 'waiting_reason' => $running ? null : 'runner_offline', 'bot_id' => $kira, 'cli' => 'claude', 'model' => 'sonnet', 'model_source' => 'default',",
      "    'runner_id' => $runner->id, 'project_id' => $item->project_id, 'work_item_id' => $item->id, 'context' => [], 'attempt' => 1,",
      "    'started_at' => $running ? now() : null, 'lease_expires_at' => $running ? now()->addHour() : null,",
      '  ]);',
      '}',
      'echo $runner->id, PHP_EOL;',
    ].join('\n'),
  );
  expect(id).toMatch(/^[0-9a-z]{26}$/);
  return { id, name: payload.name };
}
