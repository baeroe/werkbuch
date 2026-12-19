/*
 * Query keys, one place for all of them. Every resource has `all` (the prefix of everything it caches, for
 * invalidation), `list(args)` and `detail(id)`:
 *
 *   qk.workItems.all            ['work-items']
 *   qk.workItems.list(args)     ['work-items', 'list', args]
 *   qk.workItems.detail('WEB-47')
 *
 * The pages of a long list are lists of their own (`qk.workItems.list({...args, cursor})`, also the pages of every
 * group), so the optimistic item changes reach them; the groups and counts of item lists (`qk.workItems.groups`,
 * `qk.workItems.counts`) lie under `qk.workItems.all` too, so every item change makes them stale.
 *
 * Hooks follow the names of the API (`@/api`): `listX` -> `useXs(args)`, `getX` -> `useX(id)`, and a mutation per
 * function (`useCreateX`, `useUpdateX`, `useSaveX`, `useDeleteX` …). The variables of a mutation are the parameter
 * of the API function when it has exactly one, otherwise an object with the parameters by name:
 *
 *   useArchiveWorkItem().mutate('WEB-42')                       archiveWorkItem(id)
 *   useUpdateWorkItem().mutate({ id, patch, base_description_version? })
 *   useTransitionWorkItem().mutate({ id, to_state_id, resolution_id? })
 *
 * Components never call `@/api` directly, only these hooks. Resources of later phases have their keys here already.
 * The work items have no `meta` key: progress, blocked and blocking come with every item (P7). `stateUsage` counts the
 * items per state for the mapping of states: whatever moves items between states, creates or deletes them makes it
 * stale (the item mutations, saving and switching a workflow). The activity of an item mixes its history and its
 * comments (A247): `qk.activity` holds the history, `qk.comments` the comments; whatever changes a comment makes both
 * stale.
 */

function resource<Name extends string>(name: Name) {
  return {
    all: [name] as const,
    list: (args: unknown = {}) => [name, 'list', args] as const,
    detail: (id: string) => [name, 'detail', id] as const,
  };
}

export const qk = {
  organization: resource('organization'),
  users: resource('users'),
  invitations: resource('invitations'),
  tokens: resource('tokens'),
  twoFactor: resource('two-factor'),
  projects: resource('projects'),
  members: resource('members'),
  workflows: resource('workflows'),
  workItemTypes: resource('work-item-types'),
  properties: resource('properties'),
  labels: resource('labels'),
  relationTypes: resource('relation-types'),
  resolutions: resource('resolutions'),
  workItems: {
    ...resource('work-items'),
    /** The groups of a list (`useWorkItemGroups`) and the counts of named filters (`useWorkItemCounts`). */
    groups: (args: unknown) => ['work-items', 'groups', args] as const,
    counts: (args: unknown) => ['work-items', 'counts', args] as const,
  },
  stateUsage: resource('state-usage'),
  attachments: resource('attachments'),
  activity: resource('activity'),
  /** The comments of an item: `qk.comments.list({ item, pages: 'all' })`; `reaction` is the mutation key of the reactions. */
  comments: { ...resource('comments'), reaction: ['comments', 'reaction'] as const },
  /** The questions of an item (WEBU-247): `qk.questions.list({ item, pages: 'all' })`. */
  questions: resource('questions'),
  /** „Zu tun“ of the reader (WEBU-249): the dashboard and the count in the sidebar, `qk.todo.list({})`. */
  todo: resource('todo'),
  /** Who can be mentioned with `@`: `qk.mentions.list({ project, q })`. */
  mentions: resource('mentions'),
  /**
   * What a stored reference names, one entry per id: an item (`useItemRef`) or a wiki page (`usePageRef`); a hidden
   * one is an error 404.
   */
  references: {
    all: ['references'] as const,
    item: (id: string) => ['references', 'item', id] as const,
    page: (id: string) => ['references', 'page', id] as const,
  },
  views: resource('views'),
  favorites: resource('favorites'),
  notifications: resource('notifications'),
  preferences: resource('preferences'),
  /** The wiki: `qk.pages.list({ project })` is the tree of a project, `qk.pages.detail(id)` a page with its text. */
  /** `item(id)` is the wiki pages that name an item: no `list` or `detail` key, so no tree scan reads it as a tree. */
  pages: { ...resource('pages'), item: (id: string) => ['pages', 'item', id] as const },
  /** The versions of a page: `qk.pageVersions.list({ page })` (without text), `qk.pageVersions.detail(id)` (one with). */
  pageVersions: resource('page-versions'),
  templates: resource('templates'),
  templateRuns: resource('template-runs'),
  /** The next terms of a schedule while it is edited: apart from `templates`, so no template change reloads it. */
  schedulePreview: resource('schedule-preview'),
  /** `qk.automations.save(key)` is the mutation key of switching one automation of the organisation. */
  automations: { ...resource('automations'), save: (key: string) => ['automations', 'save', key] as const },
  webhooks: resource('webhooks'),
  /** The MCP servers of the organisation (`qk.mcpServers.list({ pages: 'all' })`). */
  mcpServers: resource('mcp-servers'),
  /** The skills of the organisation, their versions, the proposals and the skills of a project (WEBU-169). */
  skills: resource('skills'),
  deliveries: resource('deliveries'),
  /** Runners (`qk.runners.list({ pages: 'all' })`) and a pairing code while its dialog waits (`qk.pairings.detail(id)`). */
  runners: resource('runners'),
  pairings: resource('pairings'),
  /**
   * The runs of agents: those that still have to happen or happen now (`qk.runs.list({ active: true })`), those of an
   * item (`qk.runs.list({ item })`), and the log of a run (`qk.runs.log(id)`, the lines so far).
   */
  runs: {
    ...resource('runs'),
    log: (id: string) => ['runs', 'log', id] as const,
  },
  /** The agent configuration of a bot: `qk.agentConfigs.detail(botId)`. */
  agentConfigs: resource('agent-configs'),
  /**
   * The working rules of the organization (`qk.agentRules.list({})`), the agent settings of a project
   * (`qk.projectAgents.detail(projectId)`) and its variables (`qk.projectAgents.variables(projectId)`).
   */
  agentRules: resource('agent-rules'),
  projectAgents: {
    ...resource('project-agents'),
    variables: (projectId: string) => ['project-agents', 'variables', projectId] as const,
  },
  /** The GitHub connection (`qk.github.detail('status')`) and the repo of a project (`qk.repository.detail(projectId)`). */
  github: resource('github'),
  repository: resource('repository'),
  system: resource('system'),
  search: resource('search'),
} as const;

/** What every query hook takes besides its arguments. */
export interface HookOptions {
  /** `false` waits, e.g. until an id is known. */
  enabled?: boolean;
}
