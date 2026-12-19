/*
 * The paths of the app (the routes of the clickdummy's README, without the hash router) and the links that do not go
 * through Inertia: the addresses people copy (item link, invitation) and the base address of the API snippets. Screens
 * link with Inertia's <Link href={paths.inbox()}>, never with a literal path.
 */

import { usePage } from '@inertiajs/react';

type ProjectLayout = 'board' | 'table' | 'timeline';

const segment = encodeURIComponent;
/** `/base` or `/base/<part>`. */
const below = (base: string, part?: string) => (part === undefined ? base : `${base}/${segment(part)}`);

export const paths = {
  home: () => '/',
  dashboard: () => '/',
  myItems: () => '/my-items',
  created: () => '/created',
  subscribed: () => '/subscribed',
  inbox: () => '/inbox',
  views: () => '/views',
  view: (id: string) => `/views/${segment(id)}`,
  /** The overview with the dialog "New view" open (the sidebar's "Create view"). */
  newView: () => '/views?create=1',
  projects: () => '/projects',
  /** The overview with the dialog "New project" open (the sidebar's "Create project"). */
  newProject: () => '/projects?create=1',
  project: (identifier: string, layout?: ProjectLayout) => `/projects/${segment(identifier)}${layout ? `?layout=${layout}` : ''}`,
  wiki: (identifier: string, pageId?: string) => below(`/projects/${segment(identifier)}/wiki`, pageId),
  templates: (identifier: string, templateId?: string) => below(`/projects/${segment(identifier)}/templates`, templateId),
  projectSettings: (identifier: string, section?: string) => below(`/projects/${segment(identifier)}/settings`, section),
  item: (key: string) => `/items/${segment(key)}`,
  settings: (section?: string) => below('/settings', section),
  /** The editor of a workflow, a view of the workflows section (P17). */
  workflow: (id: string) => `/settings/workflows?workflow=${segment(id)}`,
  /** The editor with a new workflow, as a copy of `from` when given. */
  newWorkflow: (from?: string) => `/settings/workflows?workflow=new${from === undefined ? '' : `&from=${segment(from)}`}`,
  /** The log of deliveries of a webhook, a view of the webhooks section. */
  webhookDeliveries: (id: string) => `/settings/webhooks?deliveries=${segment(id)}`,
  /** A bot as an agent, a view of the bots section (WEBU-27). */
  botAgent: (id: string) => `/settings/bots?agent=${segment(id)}`,
  me: (section?: string) => below('/me', section),
  login: () => '/login',
  logout: () => '/logout',
  forgotPassword: () => '/forgot-password',
  resetPassword: (token: string, email: string) => `/reset-password/${segment(token)}?email=${segment(email)}`,
  invitation: (token: string) => `/invitations/${segment(token)}`,
};

/** The full address of an app path, to copy or send: `https://host/items/WEB-47`. */
export function appUrl(path: string): string {
  return `${window.location.origin}${path}`;
}

/** The address of this instance, for the REST and MCP snippets. */
export function instanceOrigin(): string {
  return window.location.origin;
}

/** One parameter of the query of the current page (`?workflow=…`), or null when it is not there. */
export function useSearchParam(name: string): string | null {
  const { url } = usePage();
  return new URL(url, window.location.origin).searchParams.get(name);
}

/** Whether the current page is `to` (with `end`) or lies below it, or is one of `also`; the query is ignored. */
export function useActivePath(to: string, end = false, also: string[] = []): boolean {
  const { url } = usePage();
  const path = url.split(/[?#]/)[0].replace(/(?<=.)\/$/, '');
  return (end ? path === to : path === to || path.startsWith(`${to}/`)) || also.includes(path);
}
