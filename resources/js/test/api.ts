/*
 * A fake REST API for tests of API functions, hooks and screens: `fetch` answers from a table of routes.
 *
 *   const api = mockApi({
 *     'GET /api/v1/projects': () => ({ body: { data: [web], links: {}, meta: { next_cursor: null, total: 1 } } }),
 *     'DELETE /api/v1/projects/p1': () => ({ status: 202 }),
 *   });
 *   …
 *   api.restore();
 *
 * A route is `<METHOD> <path>` without the query; it gets the parsed JSON body and the full URL. An answer without
 * `body` is empty (204 unless `status` says otherwise); a body is sent as JSON, as a problem document from 400 on. A call
 * no route knows rejects, so a test never waits on a request it did not expect; only the search, the runs of agents, the
 * comments, the questions and the wiki pages of an item answer empty without a route (`fallbackRoute`).
 */

import { emptySearch } from './fixtures';

/** `file`: a body that is no JSON, sent as it is with its type (a PDF, `application/pdf`). */
export type MockRoute = (body: unknown, url: URL) => { status?: number; body?: unknown; file?: { body: string; type: string } };

export interface MockCall {
  method: string;
  /** Path and query, as the API layer asked for it: `/api/v1/projects?include_archived=1`. */
  url: string;
  body: unknown;
}

export interface MockApi {
  calls: MockCall[];
  restore(): void;
}

function answer({ status, body, file }: { status?: number; body?: unknown; file?: { body: string; type: string } }): Response {
  if (file !== undefined) {
    return new Response(file.body, { status: status ?? 200, headers: { 'Content-Type': file.type } });
  }
  if (body === undefined) {
    return new Response(null, { status: status ?? 204 });
  }
  const code = status ?? 200;

  return new Response(JSON.stringify(body), {
    status: code,
    headers: { 'Content-Type': code >= 400 ? 'application/problem+json' : 'application/json' },
  });
}

/** Answers the search with no hits until a test sets the route itself (the palette of any screen searches the root list). */
const searchRoute: MockRoute = () => ({ body: { data: emptySearch } });

/** Answers the comments (and the questions) of any item with none until a test sets the route itself (every activity reads them, A247). */
const commentsRoute: MockRoute = () => ({ body: { data: [], links: {}, meta: { next_cursor: null, total: 0 } } });

/** Answers the wiki pages of any item with none until a test sets the route itself (every item detail reads them). */
const itemPagesRoute: MockRoute = () => ({ body: { data: [], links: {}, meta: { next_cursor: null, total: 0 } } });

/** Answers the runs of agents (of an item) with none until a test sets the route itself (every item detail reads them). */
const runsRoute: MockRoute = () => ({ body: { data: [], links: {}, meta: { next_cursor: null, total: 0 } } });

/** The route a test left out but every screen of its kind asks for. */
function fallbackRoute(method: string, path: string): MockRoute | undefined {
  if (method !== 'GET') return undefined;
  if (path === '/api/v1/search') return searchRoute;
  if (path === '/api/v1/runs') return runsRoute;
  if (/^\/api\/v1\/work-items\/[^/]+\/pages$/.test(path)) return itemPagesRoute;
  if (/^\/api\/v1\/work-items\/[^/]+\/questions$/.test(path)) return commentsRoute;
  return /^\/api\/v1\/work-items\/[^/]+\/comments$/.test(path) ? commentsRoute : undefined;
}

export function mockApi(routes: Record<string, MockRoute>): MockApi {
  const original = globalThis.fetch;
  const calls: MockCall[] = [];

  globalThis.fetch = (input: RequestInfo | URL, init: RequestInit = {}) => {
    const url = new URL(String(input), window.location.origin);
    const method = init.method ?? 'GET';
    const body: unknown = typeof init.body === 'string' ? JSON.parse(init.body) : undefined;
    calls.push({ method, url: `${url.pathname}${url.search}`, body });

    const route = routes[`${method} ${url.pathname}`] ?? fallbackRoute(method, url.pathname);
    if (route === undefined) {
      return Promise.reject(new Error(`mockApi: no route for ${method} ${url.pathname}`));
    }

    return Promise.resolve(answer(route(body, url)));
  };

  return {
    calls,
    restore: () => {
      globalThis.fetch = original;
    },
  };
}

/** What a body of `POST /api/v1/work-items/query` asks for, read for fake lists. */
export interface QueriedItems {
  /** `shorthand.project` or the value of a condition `project is`. */
  project?: string;
  /** `shorthand.parent`. */
  parent?: string;
  /** `q` (only the groups send one; no list sends `shorthand.q` any more, 21b-M4). */
  q?: string;
  /** A condition `epic is true`. */
  epic: boolean;
  lean: boolean;
  cursor?: string;
}

export function queried(body: unknown): QueriedItems {
  const query = (body ?? {}) as {
    shorthand?: { project?: string; parent?: string };
    filter?: { conditions: { field: string; op: string; value?: unknown }[] };
    q?: string;
    lean?: boolean;
    cursor?: string;
  };
  const conditions = query.filter?.conditions ?? [];
  const project = conditions.find((condition) => condition.field === 'project' && condition.op === 'is')?.value as string | undefined;
  return {
    project: query.shorthand?.project ?? project,
    parent: query.shorthand?.parent,
    q: query.q,
    epic: conditions.some((condition) => condition.field === 'epic' && condition.value === true),
    lean: query.lean === true,
    cursor: query.cursor,
  };
}
