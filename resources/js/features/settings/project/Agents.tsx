/*
 * Project → Agenten (spec 10.3, 11.3; a port of the click dummy's `Agents.tsx`, WEBU-27 and WEBU-32): how agents work in
 * this project. One form, saved as a whole from the bar at the bottom (⌘↵), in six sheets:
 * - Repository: the repo (1:1) and its base branch, the merge method, the review agent (a bot of the project; one that
 *   does not work as an agent or may not edit items stands greyed with the reason), reviews of PRs of persons, the
 *   comment at the PR, and the other repos of its installation a run may read (WEBU-301). The repo goes through
 *   `PUT …/repository`, the rest through `PUT …/agents`: only what changed.
 * - Release-Tickets (WEBU-104): off, tags (their patterns) or branches (the release branch), saved with the repo; where
 *   the last update stands and the open release ticket.
 * - Worktree: the setup and teardown commands the runner runs around a worktree (spec 8.4), and the variables of the
 *   project their setup and stop commands see (WEBU-178): readers see the names, admins add, replace and remove. A
 *   stored value never comes back: its row says it is stored, an empty value keeps it. They go through
 *   `PUT …/variables`, as a whole.
 * - Status je Schritt: read only. The steps belong to the workflow (spec 7.4) and are set in the workflow editor.
 * - Bremsen: corrections and conflicts per strand before the item goes back to the bot's responsible person.
 * - Modelle: per kind of run, `cli:model`; the model labels of the organization go first (Organisation → Labels).
 * - Projektinformationen und Regeln: one Markdown text for every kind of run.
 * Below the form, apart from it, the MCP servers of the project (`McpServers.tsx`, WEBU-136) and its skills (`Skills.tsx`,
 * WEBU-169): their switches apply at once.
 * Above them the guard against an unauthorized merge: werkbuch detected a push of the app to the base branch that no
 * merge of werkbuch explains, every strand of the project pauses until a project admin confirms. Without all three
 * steps, agents are off in the project and say so. Everybody in the project reads; project admins change and confirm.
 */

import { Link } from '@inertiajs/react';
import { CircleAlert, GitBranch, Plus, ShieldAlert, X } from 'lucide-react';
import { Fragment, useId, useMemo, useRef, useState, type ChangeEvent, type FormEvent } from 'react';
import { useQueries } from '@tanstack/react-query';
import { ApiError } from '@/api/client';
import { Avatar } from '@/components/ui/Avatar';
import { Banner } from '@/components/ui/Banner';
import { Button } from '@/components/ui/Button';
import { Checkbox } from '@/components/ui/Checkbox';
import { cx } from '@/components/ui/cx';
import { ToneDot } from '@/components/ui/Chip';
import { IconButton } from '@/components/ui/IconButton';
import { Input } from '@/components/ui/Input';
import { SegmentedControl } from '@/components/ui/SegmentedControl';
import { Select } from '@/components/ui/Select';
import { StatusIcon } from '@/components/ui/StatusIcon';
import { labelClass } from '@/components/ui/styles';
import { Switch } from '@/components/ui/Switch';
import { Textarea } from '@/components/ui/Textarea';
import { toast } from '@/components/ui/toast';
import { useUserMap } from '@/components/fields/itemData';
import { AGENT_STEPS, ALL_STEPS, botModels, isModelLabel, missingSteps, parseModel, RUN_TYPES, STEP_CATEGORIES, stepsComplete } from '@/domain/agents';
import { useProjectAgents, useProjectVariables, useSaveProjectAgents, useSaveProjectVariables } from '@/hooks/agents';
import { useLabels } from '@/hooks/catalog';
import { useConfirmMergeGuard, useGitHub, useProjectRepository, useSetProjectRepository } from '@/hooks/github';
import { useSettle } from '@/hooks/mutation';
import { itemRefQuery, useItemRef } from '@/hooks/richText';
import { useWorkflows } from '@/hooks/workflows';
import { fieldErrors, noticeOf, notifyError } from '@/lib/errors';
import { focusWhenLost } from '@/lib/focusOrigin';
import { intlLocale, t, tx, type TranslationKey } from '@/lib/i18n';
import { paths } from '@/lib/links';
import { usePermissions } from '@/lib/permissions';
import type { AgentStep, GitHubStatus, Label, ListedItem, MergeGuard, MergeMethod, Project, ProjectAgents, ProjectRelease, ProjectRepository, ProjectVariable, ReleaseInput, ReleaseMode, ReleasePrepare, RunType, StateCategory, Workflow } from '@/types';
import { EffortField, ModelChoice } from '../agents/ModelField';
import { runName } from '../agents/runTypes';
import { SaveBar } from '../agents/SaveBar';
import { focusNeighbour, useDraft, useFieldErrors, useSaveShortcut } from '../frame/form';
import { formatDateTime, useOrgZone } from '../frame/format';
import { LeaveGuard } from '../frame/LeaveGuard';
import { FieldGroup, Loaded, Measure, readOnlyField, ReadOnlyValue, SettingsCard, SettingsSkeleton } from '../frame/parts';
import { McpServers } from './McpServers';
import { Skills } from './Skills';
import type { ProjectSectionProps } from './sectionProps';

const NO_REPO = '__none';

const linkClass = 'font-medium text-accent-text underline-offset-2 hover:underline';

const STEP_NAMES: Record<AgentStep, TranslationKey> = {
  working: 'catalog.agent_step.working',
  review: 'catalog.agent_step.review',
  merged: 'catalog.agent_step.merged',
  ready: 'catalog.agent_step.ready',
  blocked: 'catalog.agent_step.blocked',
};

const STEP_HINTS: Record<AgentStep, TranslationKey> = {
  working: 'settings.project.agents.step_hint.working',
  review: 'settings.project.agents.step_hint.review',
  merged: 'settings.project.agents.step_hint.merged',
  ready: 'settings.project.agents.step_hint.ready',
  blocked: 'settings.project.agents.step_hint.blocked',
};

/** The categories a step accepts in words, "Unstarted oder Backlog". */
const categoriesText = (categories: readonly StateCategory[]): string =>
  new Intl.ListFormat(intlLocale(), { type: 'disjunction' }).format(categories.map((category) => t(`catalog.category.${category}`)));

const NO_BOT = '__none';

interface Fields {
  repository_id: string;
  base_branch: string;
  /** The other repos a run may read, in the order of the repos of GitHub. */
  read_repository_ids: string[];
  merge_method: MergeMethod;
  merge_up_to_date: boolean;
  merge_dependabot: boolean;
  ticket_base_ci: boolean;
  manager_backlog: boolean;
  manager_max_waiting: string;
  review_bot_id: string;
  review_person_prs: boolean;
  comment_on_pr: boolean;
  setup_command: string;
  stop_command: string;
  teardown_command: string;
  max_corrections: string;
  max_conflicts: string;
  fresh_correction_session: boolean;
  models: Record<RunType, string | null>;
  efforts: Record<RunType, string | null>;
  instructions: string;
  release_mode: ReleaseMode;
  /** One tag pattern per line. */
  release_tag_patterns: string;
  release_branch: string;
  release_prepare: ReleasePrepare;
  variables: VariableRow[];
}

/**
 * A row of the variables. `stored`: the server has a value under this name, which never comes back; an empty value keeps
 * it, and its name stays (another name would be a new variable). The key of a stored row is its name, so the rows of the
 * server compare equal when they are read again.
 */
type VariableRow = { key: string; name: string; value: string; stored: boolean };

/** At most this many variables (`SetProjectVariables::MAX`). */
const MAX_VARIABLES = 30;

const variableRowsOf = (variables: readonly ProjectVariable[]): VariableRow[] => variables.map(({ name }) => ({ key: `stored:${name}`, name, value: '', stored: true }));

/** The fields that go through `PUT …/repository`; all others through `PUT …/agents`. */
const REPO_FIELDS: (keyof Fields)[] = ['repository_id', 'base_branch', 'read_repository_ids', 'release_mode', 'release_tag_patterns', 'release_branch', 'release_prepare'];

/** Where a 422 of `PUT …/repository` is shown: its fields and the release fields by their path. */
const REPO_PLACED = ['repository_id', 'base_branch', 'read_repository_ids', 'release', 'release.mode', 'release.tag_patterns', 'release.branch', 'release.prepare'];

const RELEASE_MODES: ReleaseMode[] = ['off', 'tags', 'branches'];

const RELEASE_PREPARES: ReleasePrepare[] = ['tag', 'pull_request'];

/** The release fields of a stored setting; a project without one (or another repo) starts off with the default patterns. */
const releaseFieldsOf = (release: ProjectRelease | null | undefined) => ({
  release_mode: release?.mode ?? ('off' as ReleaseMode),
  release_tag_patterns: (release?.tag_patterns ?? DEFAULT_TAG_PATTERNS).join('\n'),
  release_branch: release?.branch ?? '',
  release_prepare: release?.prepare ?? ('tag' as ReleasePrepare),
});

/** The default patterns of the server (`TagPatterns::DEFAULT`), shown for another repo before it is saved. */
const DEFAULT_TAG_PATTERNS = ['v{major}.{minor}.{patch}', 'v{major}.{minor}.{patch}-rc.{n}'];

/** The release setting as `PUT …/repository` takes it: only the field of the mode; no pattern is the default. */
function releaseInput(value: Fields): ReleaseInput {
  if (value.release_mode === 'tags') {
    const patterns = value.release_tag_patterns.split('\n').map((line) => line.trim()).filter((line) => line !== '');
    return { mode: 'tags', tag_patterns: patterns.length > 0 ? patterns : null, prepare: value.release_prepare };
  }
  if (value.release_mode === 'branches') return { mode: 'branches', branch: textOrNull(value.release_branch.trim()) };
  return { mode: 'off' };
}

const readIdsOf = (link: ProjectRepository | null | undefined) => (link?.read_repositories ?? []).map((repo) => repo.id);

const fieldsOf = (link: ProjectRepository | null, settings: ProjectAgents, variables: readonly ProjectVariable[]): Fields => ({
  repository_id: link?.repository.id ?? NO_REPO,
  base_branch: link?.base_branch ?? '',
  read_repository_ids: readIdsOf(link),
  merge_method: settings.merge_method,
  merge_up_to_date: settings.merge_up_to_date,
  merge_dependabot: settings.merge_dependabot,
  ticket_base_ci: settings.ticket_base_ci,
  manager_backlog: settings.manager_backlog,
  manager_max_waiting: String(settings.manager_max_waiting),
  review_bot_id: settings.review_bot_id ?? NO_BOT,
  review_person_prs: settings.review_person_prs,
  comment_on_pr: settings.comment_on_pr,
  setup_command: settings.setup_command ?? '',
  stop_command: settings.stop_command ?? '',
  teardown_command: settings.teardown_command ?? '',
  max_corrections: String(settings.max_corrections),
  max_conflicts: String(settings.max_conflicts),
  fresh_correction_session: settings.fresh_correction_session,
  models: Object.fromEntries(RUN_TYPES.map((type) => [type, settings.models[type] ?? null])) as Record<RunType, string | null>,
  efforts: Object.fromEntries(RUN_TYPES.map((type) => [type, settings.efforts?.[type] ?? null])) as Record<RunType, string | null>,
  instructions: settings.instructions ?? '',
  ...releaseFieldsOf(link?.release),
  variables: variableRowsOf(variables),
});

const textOrNull = (text: string) => (text.trim() === '' ? null : text);

/** A brake as the server takes it: a whole number of 1 to `BRAKE_MAX`; null for anything else. */
export const BRAKE_MAX = 10;

/** The most items a developer bot waits with (`SaveProjectAgents::WAITING_MAX`). */
const WAITING_MAX = 50;
export function parseBrake(text: string, max = BRAKE_MAX): number | null {
  if (!/^\s*\d{1,2}\s*$/.test(text)) return null;
  const value = Number(text);
  return value >= 1 && value <= max ? value : null;
}

const MERGE_METHODS: MergeMethod[] = ['squash', 'merge', 'rebase'];

/* ------------------------------------------------------------------- unauthorized merge */

/** The items of the runs that pushed, as links with their key, in a list of the language ("WEB-47 und WEB-48"). */
function RunItems({ items }: { items: ListedItem[] }) {
  const parts = new Intl.ListFormat(intlLocale(), { type: 'conjunction' }).formatToParts(items.map((item) => item.key));
  let at = 0;
  return (
    <>
      {parts.map((part, index) => {
        if (part.type === 'literal') return <Fragment key={index}>{part.value}</Fragment>;
        const item = items[at++]!;
        return (
          <Link key={item.id} href={paths.item(item.key)} className={linkClass}>
            {item.key}
          </Link>
        );
      })}
    </>
  );
}

/**
 * werkbuch detected a push of the app to the base branch that no merge of werkbuch explains (spec 11.3): every strand
 * of the project pauses until a project admin confirms; the strands then go on with a correction. The items of the
 * runs that pushed are named once the reader sees them (an item the reader does not see stays out).
 */
function MergeGuardBanner({ project, guard, canManage, unprotected, pending, onConfirm }: { project: Project; guard: MergeGuard; canManage: boolean; unprotected: boolean; pending: boolean; onConfirm: () => void }) {
  const zone = useOrgZone();
  const ids = [...new Set(guard.runs.flatMap((run) => (run.item_id ? [run.item_id] : [])))];
  const refs = useQueries({ queries: ids.map((id) => itemRefQuery(id)) });
  const items = refs.flatMap((ref) => (ref.data ? [ref.data] : []));
  const branch = guard.branch ?? '';
  const sha = (guard.sha ?? '').slice(0, 7);
  const parts = { time: guard.detected_at ? formatDateTime(guard.detected_at, zone) : '', branch, sha, items: <RunItems items={items} /> };
  const what = guard.detected_at ? (items.length > 0 ? 'pushed_at_runs' : 'pushed_at') : items.length > 0 ? 'pushed_runs' : 'pushed';

  // an alert is announced as it first shows: it waits for the items of its runs (a hidden one settles too), so it is
  // announced once with its whole sentence, not again when the links come
  if (refs.some((ref) => ref.isPending)) return null;

  return (
    <Banner
      tone="danger"
      role="alert"
      aria-labelledby="merge-guard-title"
      icon={ShieldAlert}
      title={<span id="merge-guard-title">{t('settings.project.agents.guard.title', { identifier: project.identifier })}</span>}
      action={
        canManage ? (
          <Button variant="secondary" size="sm" pending={pending} onClick={onConfirm} aria-describedby="merge-guard-title" data-confirm-guard="">
            {t('settings.project.agents.guard.confirm')}
          </Button>
        ) : undefined
      }
    >
      <Measure>
        {tx(`settings.project.agents.guard.${what}`, parts)}{' '}
        {canManage ? t('settings.project.agents.guard.admin') : t('settings.project.agents.guard.reader')}
        {canManage && unprotected && ` ${t('settings.project.agents.guard.unprotected', { branch })}`}
      </Measure>
    </Banner>
  );
}

/* ----------------------------------------------------------------------- status steps */

/** A step and the status the workflow gives it, to read: the steps are set in the workflow editor. */
function StepRow({ step, workflow }: { step: AgentStep; workflow: Workflow }) {
  const state = workflow.states.find((entry) => entry.id === workflow.agent_states[step]);
  return (
    <div className="grid grid-cols-[12rem_minmax(0,1fr)] items-start gap-x-4 gap-y-1">
      <dt className="min-w-0">
        <span className="block text-ui font-semibold text-ink">{t(STEP_NAMES[step])}</span>
        <span className="block text-sm text-pretty text-muted">{t('settings.project.agents.step_line', { hint: t(STEP_HINTS[step]), categories: categoriesText(STEP_CATEGORIES[step]) })}</span>
      </dt>
      <dd className="flex items-center gap-2 pt-0.5 text-ui text-ink">
        {state ? (
          <>
            <StatusIcon icon={state.icon} category={state.category} label={state.name} aria-hidden="true" />
            {state.name}
          </>
        ) : (
          <span className="text-muted">{t('settings.project.agents.no_state')}</span>
        )}
      </dd>
    </div>
  );
}

/* ------------------------------------------------------------------------ model labels */

/** The model labels of the organization, which go before the project's models; they are set in Organisation → Labels. */
function ModelLabels({ labels, canManage }: { labels: readonly Label[]; canManage: boolean }) {
  const link = canManage ? (
    <Link href={paths.settings('labels')} className={linkClass}>
      {t('settings.project.agents.model_labels.edit')}
    </Link>
  ) : null;
  return (
    <div className="flex flex-col gap-2">
      <p className={labelClass}>{t('settings.project.agents.model_labels.title')}</p>
      {labels.length === 0 ? (
        <Measure>
          <span className="text-sm text-muted">{t('settings.project.agents.model_labels.none')}</span> {link}
        </Measure>
      ) : (
        <>
          <Measure>
            <span className="text-sm text-muted">{t('settings.project.agents.model_labels.text')}</span> {link}
          </Measure>
          <ul aria-label={t('settings.project.agents.model_labels.list')} className="flex flex-wrap gap-2">
            {labels.map((label) => (
              <li key={label.id} className="inline-flex h-7 items-center gap-1.5 rounded-chip border border-line bg-surface px-2 text-sm">
                <ToneDot tone={label.color} className="size-2.5" />
                <span className="font-medium text-ink">{label.name}</span>
                <span className="text-muted" translate="no">
                  {parseModel(label.agent_model)?.model ?? label.agent_model}
                </span>
              </li>
            ))}
          </ul>
        </>
      )}
    </div>
  );
}

/** A setting that is on or off, with its sentence; read only, the switch is disabled like the automations. */
/**
 * A setting that is on or off, with its sentence; read only, the switch is disabled like the automations. `reason` locks
 * it for something else on the page, said below the sentence (a disabled switch takes no focus, so the reason is text).
 */
function SwitchRow({ title, text, checked, readOnly, reason = null, onChange }: { title: string; text: string; checked: boolean; readOnly: boolean; reason?: string | null; onChange: (on: boolean) => void }) {
  const id = useId();
  return (
    <div className="flex items-start justify-between gap-4">
      <div className="min-w-0">
        <p className="text-ui font-semibold text-ink">{title}</p>
        <p id={id} className="mt-0.5 max-w-[60ch] text-sm text-pretty text-muted">
          {text}
          {reason && <span className="mt-1 block font-medium text-ink">{reason}</span>}
        </p>
      </div>
      <Switch label={<span className="sr-only">{title}</span>} className="min-w-0 justify-center" aria-describedby={id} checked={checked} disabled={readOnly || reason !== null} onCheckedChange={onChange} />
    </div>
  );
}

/* ---------------------------------------------------------------------- release tickets */

/** Where the last update of the release tickets stands: its time or its error, the last release and the open ticket. */
function ReleaseState({ release }: { release: ProjectRelease }) {
  const zone = useOrgZone();
  const open = useItemRef(release.open_item_id);
  return (
    <div className="flex flex-col gap-1 text-sm text-pretty text-muted" data-release-state="">
      {release.error ? (
        <Banner tone="danger" icon={CircleAlert} title={t('settings.project.agents.release.error')}>
          <Measure>
            <span translate="no">{release.error}</span>{' '}
            {release.synced_at ? t('settings.project.agents.release.error_since', { time: formatDateTime(release.synced_at, zone) }) : t('settings.project.agents.release.error_never')}
          </Measure>
        </Banner>
      ) : (
        <p>{release.synced_at ? t('settings.project.agents.release.synced', { time: formatDateTime(release.synced_at, zone) }) : t('settings.project.agents.release.pending')}</p>
      )}
      {release.released_name && <p>{t('settings.project.agents.release.released', { name: release.released_name })}</p>}
      {open.data ? (
        <p>
          {tx('settings.project.agents.release.open', {
            item: (
              <Link href={paths.item(open.data.key)} className={linkClass}>
                {`${open.data.key} ${open.data.title}`}
              </Link>
            ),
          })}
        </p>
      ) : (
        // an open ticket the reader does not see (or still loads) is not named
        !release.open_item_id && <p>{t('settings.project.agents.release.no_open')}</p>
      )}
    </div>
  );
}

/**
 * The release tickets of the project (spec 5.1, 7): off, tags or branches, with the patterns (and what comes before the tag,
 * WEBU-264) or the release branch, and
 * where the last update stands. Only with a repo; another repo in the draft starts off and shows no state yet.
 */
function ReleaseCard({
  value,
  stored,
  canManage,
  readOnlyReason,
  errors,
  onEdit,
}: {
  value: Fields;
  stored: ProjectRelease | null;
  canManage: boolean;
  readOnlyReason: string | null;
  errors: Record<string, string | undefined>;
  onEdit: (patch: Partial<Fields>, ...paths: string[]) => void;
}) {
  const modeLabel = t('settings.project.agents.release.mode');
  const prepareLabel = t('settings.project.agents.release.prepare');
  return (
    <SettingsCard title={t('settings.project.agents.release.title')} description={t('settings.project.agents.release.description')}>
      {value.repository_id === NO_REPO ? (
        <p className="text-sm text-muted">{t('settings.project.agents.release.no_repo')}</p>
      ) : (
        <>
          <div className="flex flex-col gap-1.5">
            {readOnlyReason !== null ? (
              <ReadOnlyValue label={modeLabel} value={t(`settings.project.agents.release.mode_${value.release_mode}`)} reason={readOnlyReason} />
            ) : (
              <>
                <p className={labelClass}>{modeLabel}</p>
                <div>
                  <SegmentedControl
                    label={modeLabel}
                    value={value.release_mode}
                    onValueChange={(release_mode) => onEdit({ release_mode }, 'release.mode', 'release.tag_patterns', 'release.branch', 'release')}
                    options={RELEASE_MODES.map((mode) => ({ value: mode, label: t(`settings.project.agents.release.mode_${mode}`) }))}
                  />
                </div>
                {(errors['release.mode'] ?? errors.release) && <p className="text-sm font-medium text-danger">{errors['release.mode'] ?? errors.release}</p>}
              </>
            )}
            <Measure>
              <span className="text-sm text-muted">{t(`settings.project.agents.release.hint_${value.release_mode}`)}</span>
            </Measure>
          </div>
          {value.release_mode === 'tags' && (
            <Textarea
              label={t('settings.project.agents.release.tag_patterns')}
              name="release_tag_patterns"
              rows={3}
              spellCheck={false}
              translate="no"
              autoCapitalize="none"
              value={value.release_tag_patterns}
              readOnly={!canManage}
              className={cx(!canManage && readOnlyField)}
              hint={t('settings.project.agents.release.tag_patterns_hint')}
              error={errors['release.tag_patterns']}
              onChange={(event) => onEdit({ release_tag_patterns: event.target.value }, 'release.tag_patterns')}
            />
          )}
          {value.release_mode === 'tags' && (
            <div className="flex flex-col gap-1.5">
              {readOnlyReason !== null ? (
                <ReadOnlyValue label={prepareLabel} value={t(`settings.project.agents.release.prepare_${value.release_prepare}`)} reason={readOnlyReason} />
              ) : (
                <>
                  <p className={labelClass}>{prepareLabel}</p>
                  <div>
                    <SegmentedControl
                      label={prepareLabel}
                      value={value.release_prepare}
                      onValueChange={(release_prepare) => onEdit({ release_prepare }, 'release.prepare')}
                      options={RELEASE_PREPARES.map((prepare) => ({ value: prepare, label: t(`settings.project.agents.release.prepare_${prepare}`) }))}
                    />
                  </div>
                  {errors['release.prepare'] && <p className="text-sm font-medium text-danger">{errors['release.prepare']}</p>}
                </>
              )}
              <Measure>
                <span className="text-sm text-muted">{t('settings.project.agents.release.prepare_hint')}</span>
              </Measure>
            </div>
          )}
          {value.release_mode === 'branches' && (
            <Input
              label={t('settings.project.agents.release.branch')}
              name="release_branch"
              autoComplete="off"
              spellCheck={false}
              translate="no"
              value={value.release_branch}
              readOnly={!canManage}
              className={cx(!canManage && readOnlyField)}
              hint={t('settings.project.agents.release.branch_hint')}
              error={errors['release.branch']}
              onChange={(event) => onEdit({ release_branch: event.target.value }, 'release.branch')}
            />
          )}
          {stored && stored.mode !== 'off' && <ReleaseState release={stored} />}
        </>
      )}
    </SettingsCard>
  );
}

/* ---------------------------------------------------------------------------- variables */

/**
 * The variables of the project for its setup and stop commands (WEBU-178, spec Projekt-Variablen 4): rows of name and
 * value for the admins, the names for everybody else. A refusal stands at its row (`variables.<key>.name`).
 */
function Variables({ rows, canManage, errors, onChange }: { rows: VariableRow[]; canManage: boolean; errors: Record<string, string | undefined>; onChange: (rows: VariableRow[], ...paths: string[]) => void }) {
  const next = useRef(0);
  // a row added from the keyboard takes the focus at its name
  const [added, setAdded] = useState<string | null>(null);
  const change = (key: string, patch: Partial<VariableRow>) =>
    onChange(
      rows.map((row) => (row.key === key ? { ...row, ...patch } : row)),
      ...Object.keys(patch).map((part) => `variables.${key}.${part}`),
    );
  return (
    // the line above sits on a box of its own: on the fieldset it would run through the legend
    <div className="border-t border-line pt-4">
      <fieldset className="flex min-w-0 flex-col gap-2" aria-describedby="variables-hint">
        <legend className={labelClass}>{t('settings.project.agents.variables.title')}</legend>
        <Measure>
          <span id="variables-hint" className="text-sm text-muted">
            {t('settings.project.agents.variables.hint')}
          </span>
        </Measure>
        <Banner icon={ShieldAlert} title={t('settings.project.agents.variables.readable.title')}>
          <Measure>{t('settings.project.agents.variables.readable.body')}</Measure>
        </Banner>
        {!canManage ? (
          rows.length === 0 ? (
            <p className="text-sm text-muted">{t('settings.project.agents.variables.none')}</p>
          ) : (
            <ul aria-label={t('settings.project.agents.variables.title')} className="flex flex-col divide-y divide-line rounded-card border border-line">
              {rows.map((row) => (
                <li key={row.key} className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-0.5 px-3 py-2">
                  <span className="min-w-0 font-mono text-sm break-all text-ink" translate="no">
                    {row.name}
                  </span>
                  <span className="text-sm text-muted">{t('settings.project.agents.variables.stored')}</span>
                </li>
              ))}
            </ul>
          )
        ) : (
          <>
            {rows.map((row, index) => {
              const position = { n: index + 1 };
              return (
                <div key={row.key} className="grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] items-start gap-2" data-variable-row="">
                  <div className="col-span-1">
                    <Input
                      aria-label={t('settings.project.agents.variables.name', position)}
                      autoComplete="off"
                      autoCapitalize="none"
                      spellCheck={false}
                      translate="no"
                      placeholder="STRIPE_SECRET_KEY"
                      value={row.name}
                      readOnly={row.stored}
                      autoFocus={row.key === added}
                      className={cx(row.stored && readOnlyField, 'font-mono')}
                      error={errors[`variables.${row.key}.name`]}
                      onChange={(event) => change(row.key, { name: event.target.value })}
                    />
                  </div>
                  {/* a text area, not a password field: a value may span lines (a key in PEM), and it never comes back */}
                  <Textarea
                    aria-label={t('settings.project.agents.variables.value', position)}
                    rows={1}
                    autoComplete="off"
                    autoCapitalize="none"
                    spellCheck={false}
                    translate="no"
                    placeholder={row.stored ? t('settings.project.agents.variables.value_kept') : ''}
                    className="min-h-9! font-mono"
                    value={row.value}
                    error={errors[`variables.${row.key}.value`]}
                    onChange={(event) => change(row.key, { value: event.target.value })}
                  />
                  <IconButton
                    icon={X}
                    label={t('settings.project.agents.variables.remove', position)}
                    className="mt-1"
                    onClick={(event) => {
                      focusNeighbour(event.currentTarget.closest('[data-variable-row]'), document.getElementById('variables-add'));
                      onChange(rows.filter((entry) => entry.key !== row.key), 'variables');
                    }}
                  />
                </div>
              );
            })}
            {errors.variables && <p className="text-sm font-medium text-danger">{errors.variables}</p>}
            <Button
              id="variables-add"
              variant="secondary"
              icon={Plus}
              className="self-start"
              disabledReason={rows.length >= MAX_VARIABLES ? t('settings.project.agents.variables.full', { max: MAX_VARIABLES }) : null}
              onClick={() => {
                const key = `new:${next.current++}`;
                setAdded(key);
                onChange([...rows, { key, name: '', value: '', stored: false }]);
              }}
            >
              {t('settings.project.agents.variables.add')}
            </Button>
          </>
        )}
      </fieldset>
    </div>
  );
}

/* ------------------------------------------------------------------------- the screen */

type FormProps = ProjectSectionProps & { link: ProjectRepository | null; settings: ProjectAgents; variables: ProjectVariable[]; github: GitHubStatus; workflow: Workflow; labels: Label[] };

function AgentsForm({ project, canManage, readOnlyReason, link, settings, variables, github, workflow, labels }: FormProps) {
  const form = useRef<HTMLFormElement>(null);
  const saveRepo = useSetProjectRepository();
  const saveSettings = useSaveProjectAgents();
  const saveVariables = useSaveProjectVariables();
  const [saving, setSaving] = useState(false);
  const settle = useSettle();
  const confirm = useConfirmMergeGuard();
  const users = useUserMap();
  const { can } = usePermissions();
  const draft = useDraft(useMemo(() => fieldsOf(link, settings, variables), [link, settings, variables]));
  const problems = useFieldErrors(form);
  const [notice, setNotice] = useState<string | null>(null);
  useSaveShortcut(form, canManage);
  const { value } = draft;

  const complete = stepsComplete(workflow.states, workflow.agent_states);
  const none = missingSteps(workflow.agent_states).length === AGENT_STEPS.length;
  const catalog = can('org.manage_catalog');
  const connected = github.apps.length > 0;
  const nameOf = (id: string) => users.get(id)?.name ?? t('items.someone');

  // here and not in the banner: the banner goes before the answer of the call comes back (the repo is read anew
  // first), and what the call says must still reach the person
  function confirmGuard() {
    settle(confirm.mutateAsync(project.id), {
      onSuccess: () => {
        toast({ title: t('settings.project.agents.guard.confirmed'), description: t('settings.project.agents.guard.confirmed_text'), tone: 'success' });
        // the banner went with the confirm: the focus moves to the heading of the first sheet under it
        focusWhenLost(() => document.querySelector<HTMLElement>('[data-agents-form] [data-card-heading]'), 2000);
      },
      onError: (error) => notifyError(t('settings.project.agents.guard.not_confirmed'), error, confirmGuard),
    });
  }

  function edit(patch: Partial<Fields>, ...paths: string[]) {
    draft.set(patch);
    problems.clear(...(paths.length > 0 ? paths : Object.keys(patch)));
    setNotice(null);
  }

  /** A refusal of one of the calls: at its fields, the rest as a notice; anything but a 4xx as a toast. */
  function refused(error: unknown, placed: readonly string[], fields = fieldErrors(error)) {
    if (Object.keys(fields).length > 0) problems.show(fields);
    if (error instanceof ApiError && error.status < 500) setNotice(noticeOf(error, placed));
    else notifyError(t('settings.project.agents.not_saved'), error, () => form.current?.requestSubmit());
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!canManage || saving) return;
    if (!draft.dirty) return draft.tellNothingToSave();
    const brakes = { max_corrections: parseBrake(value.max_corrections), max_conflicts: parseBrake(value.max_conflicts), manager_max_waiting: parseBrake(value.manager_max_waiting, WAITING_MAX) };
    const wrong = (Object.keys(brakes) as (keyof typeof brakes)[]).filter((key) => brakes[key] === null);
    if (wrong.length > 0) return problems.show(Object.fromEntries(wrong.map((key) => [key, t('field.brake.invalid', { max: key === 'manager_max_waiting' ? WAITING_MAX : BRAKE_MAX })])));
    const repoChanged = draft.changed.some((field) => REPO_FIELDS.includes(field));
    const settingsChanged = draft.changed.some((field) => !REPO_FIELDS.includes(field) && field !== 'variables');
    setSaving(true);
    let saved: Pick<Fields, 'repository_id' | 'base_branch' | 'read_repository_ids' | 'release_mode' | 'release_tag_patterns' | 'release_branch'> | null = null;
    try {
      if (repoChanged) {
        const repository = value.repository_id === NO_REPO ? null : value.repository_id;
        try {
          const answer = await saveRepo.mutateAsync({
            project: project.id,
            repository_id: repository,
            base_branch: repository === null || value.base_branch.trim() === '' ? null : value.base_branch.trim(),
            // only when it changed (a key not sent keeps its value); without a repo there is no setting
            ...(repository !== null && draft.changed.some((field) => field.startsWith('release_')) ? { release: releaseInput(value) } : {}),
            ...(repository !== null && draft.changed.includes('read_repository_ids') ? { read_repository_ids: value.read_repository_ids } : {}),
          });
          saved = { repository_id: answer?.repository.id ?? NO_REPO, base_branch: answer?.base_branch ?? '', read_repository_ids: readIdsOf(answer), ...releaseFieldsOf(answer?.release) };
        } catch (error) {
          return refused(error, REPO_PLACED);
        }
      }
      if (settingsChanged) {
        try {
          await saveSettings.mutateAsync({
            projectId: project.id,
            input: {
              review_bot_id: value.review_bot_id === NO_BOT ? null : value.review_bot_id,
              instructions: textOrNull(value.instructions),
              models: Object.fromEntries(RUN_TYPES.flatMap((type) => (value.models[type] ? [[type, value.models[type]]] : []))),
              efforts: Object.fromEntries(RUN_TYPES.flatMap((type) => (value.efforts[type] ? [[type, value.efforts[type]]] : []))),
              max_corrections: brakes.max_corrections!,
              max_conflicts: brakes.max_conflicts!,
              fresh_correction_session: value.fresh_correction_session,
              review_person_prs: value.review_person_prs,
              comment_on_pr: value.comment_on_pr,
              merge_method: value.merge_method,
              merge_up_to_date: value.merge_up_to_date,
              merge_dependabot: value.merge_dependabot,
              ticket_base_ci: value.ticket_base_ci,
              manager_backlog: value.manager_backlog,
              manager_max_waiting: brakes.manager_max_waiting!,
              setup_command: textOrNull(value.setup_command),
              stop_command: textOrNull(value.stop_command),
              teardown_command: textOrNull(value.teardown_command),
            },
          });
        } catch (error) {
          // what the repo call saved stays saved: its fields take the answer (equal to the repo read anew, so no
          // change any more), the others wait for the next try
          if (saved) draft.set(saved);
          return refused(error, [...SETTINGS_PLACED, ...RUN_TYPES.map((type) => `models.${type}`), ...RUN_TYPES.map((type) => `efforts.${type}`)]);
        }
      }
      if (draft.changed.includes('variables')) {
        // a row without name and value is an empty line of the form, not a variable
        const sent = value.variables.filter((row) => row.name.trim() !== '' || row.value !== '');
        try {
          await saveVariables.mutateAsync({ projectId: project.id, variables: sent.map((row) => ({ name: row.name.trim(), value: row.value === '' ? null : row.value })) });
        } catch (error) {
          if (saved) draft.set(saved);
          // the server names a row by its place in the list sent (`variables.2.value`), the form by its key
          const fields = Object.fromEntries(Object.entries(fieldErrors(error)).map(([path, message]) => [path.replace(/^variables\.(\d+)\./, (whole, at: string) => (sent[Number(at)] ? `variables.${sent[Number(at)]!.key}.` : whole)), message]));
          return refused(error, Object.keys(fieldErrors(error)).filter((path) => path === 'variables' || path.startsWith('variables.')), fields);
        }
      }
      draft.reset();
      problems.clearAll();
      setNotice(null);
      toast({
        title: t('settings.project.agents.saved'),
        description: complete ? undefined : t('settings.project.agents.saved_off', { workflow: workflow.name }),
        tone: 'success',
      });
    } finally {
      setSaving(false);
    }
  }

  // the repos the apps reach, grouped by the app of their account (A680); the one of the project stays even when GitHub
  // took it away, so the choice shows it
  const repos = github.repositories.filter((repo) => !repo.removed_at || repo.id === link?.repository.id);
  const appOf = new Map(github.apps.flatMap((app) => app.installations.map((installation) => [installation.id, app] as const)));
  const repoOptions = [
    { value: NO_REPO, label: t('settings.project.agents.no_repo') },
    ...github.apps.flatMap((app) =>
      repos
        .filter((repo) => appOf.get(repo.installation_id) === app)
        .map((repo) => {
          const other = repo.taken && repo.project?.id !== project.id;
          return {
            value: repo.id,
            label: other ? t('settings.project.agents.repo_taken', { repo: repo.full_name, project: repo.project?.identifier ?? t('settings.project.agents.another_project') }) : repo.full_name,
            icon: <GitBranch className="size-4 text-muted" aria-hidden="true" />,
            disabled: other,
            group: t('settings.github.app.title', { login: app.owner_login }),
          };
        }),
    ),
  ];
  const chosen = repos.find((repo) => repo.id === value.repository_id);
  // what a run may read besides: the other repos of the installation of the chosen one (WEBU-301)
  const readable = chosen ? github.repositories.filter((repo) => repo.installation_id === chosen.installation_id && repo.id !== chosen.id && !repo.removed_at) : [];
  const toggleRead = (id: string, on: boolean) =>
    edit({ read_repository_ids: readable.filter((repo) => (repo.id === id ? on : value.read_repository_ids.includes(repo.id))).map((repo) => repo.id) });
  const workflowLink = paths.workflow(workflow.id);

  // only a bot that works as an agent and may edit items reviews; the others stand greyed with the reason
  const reviewOptions = [
    { value: NO_BOT, label: t('settings.project.agents.review_bot.none') },
    ...settings.bots.map((bot) => {
      const user = users.get(bot.bot_id);
      const why = user?.disabled_at
        ? 'settings.project.agents.review_bot.disabled'
        : !bot.reviews
          ? 'settings.project.agents.review_bot.cannot'
          : !bot.enabled
            ? 'settings.project.agents.review_bot.off'
            : null;
      return {
        value: bot.bot_id,
        label: why ? t(why, { name: nameOf(bot.bot_id) }) : nameOf(bot.bot_id),
        icon: user ? <Avatar user={user} size="sm" decorative /> : undefined,
        disabled: why !== null && bot.bot_id !== settings.review_bot_id,
      };
    }),
  ];

  /** What no model of the project means for a kind: the model of each agent of the project for that kind. */
  function inheritText(type: RunType): string {
    const named = botModels(settings.bots, type);
    const models = [...new Set(named.map((entry) => entry.model))];
    if (models.length === 0) return t('settings.project.agents.models.as_bot');
    if (models.length === 1) return t('settings.project.agents.models.as_bot_one', { model: models[0]! });
    return t('settings.project.agents.models.as_bot_one', { model: named.map((entry) => `${nameOf(entry.bot_id)}: ${entry.model}`).join(', ') });
  }

  const area = (name: 'setup_command' | 'stop_command' | 'teardown_command' | 'instructions') => ({
    name,
    value: value[name],
    readOnly: !canManage,
    className: cx(!canManage && readOnlyField),
    error: problems.errors[name],
    onChange: (event: ChangeEvent<HTMLTextAreaElement>) => edit({ [name]: event.target.value }),
  });

  return (
    <form ref={form} noValidate onSubmit={(event) => void submit(event)} data-agents-form="" className="flex flex-col gap-6">
      {canManage && <LeaveGuard dirty={draft.dirty} what={t('settings.project.agents.leave_what')} />}
      {link?.guard && <MergeGuardBanner project={project} guard={link.guard} canManage={canManage} unprotected={link.protected === false} pending={confirm.isPending} onConfirm={confirmGuard} />}
      {!complete && (
        <Banner tone="info" title={t(none ? 'settings.project.agents.off.none' : 'settings.project.agents.off.some', { workflow: workflow.name })}>
          <Measure>
            {`${t('settings.project.agents.off.text')} `}
            {catalog ? (
              <Link href={workflowLink} className={linkClass}>
                {t('settings.project.agents.off.link')}
              </Link>
            ) : (
              t('settings.project.agents.off.reader')
            )}
          </Measure>
        </Banner>
      )}
      {notice && (
        <Banner tone="danger" role="alert" title={t('settings.project.agents.not_saved')}>
          <Measure>{notice}</Measure>
        </Banner>
      )}

      <SettingsCard focusableHeading title={t('settings.project.agents.repository.title')} description={t('settings.project.agents.repository.description')}>
        {!connected && (
          <Banner tone="neutral" icon={CircleAlert} title={t('settings.project.agents.github_off.title')}>
            {can('org.manage')
              ? tx('settings.project.agents.github_off.admin', {
                  link: (
                    <Link href={paths.settings('github')} className={linkClass}>
                      {t('settings.project.agents.github_off.link')}
                    </Link>
                  ),
                })
              : t('settings.project.agents.github_off.reader')}
          </Banner>
        )}
        <div className="grid grid-cols-[minmax(0,1fr)_12rem] items-start gap-4">
          {readOnlyReason !== null ? (
            <ReadOnlyValue label={t('settings.project.agents.repo')} value={repoOptions.find((option) => option.value === value.repository_id)?.label ?? link?.repository.full_name ?? ''} reason={readOnlyReason} />
          ) : (
            <Select
              label={t('settings.project.agents.repo')}
              value={value.repository_id}
              error={problems.errors.repository_id}
              options={repoOptions}
              onValueChange={(repository) =>
                repository &&
                // another repo starts with release tickets off (spec 5.1); back to the stored one takes its setting again
                edit({
                  repository_id: repository,
                  base_branch: repository === link?.repository.id ? link.base_branch : '',
                  read_repository_ids: repository === link?.repository.id ? readIdsOf(link) : [],
                  ...releaseFieldsOf(repository === link?.repository.id ? link.release : null),
                })
              }
            />
          )}
          <Input
            label={t('settings.project.agents.base_branch')}
            name="base_branch"
            autoComplete="off"
            spellCheck={false}
            translate="no"
            value={value.base_branch}
            placeholder={chosen?.default_branch}
            readOnly={!canManage || value.repository_id === NO_REPO}
            className={cx((!canManage || value.repository_id === NO_REPO) && readOnlyField)}
            hint={value.repository_id === NO_REPO ? t('settings.project.agents.base_branch_none') : t('settings.project.agents.base_branch_hint')}
            error={problems.errors.base_branch}
            onChange={(event) => edit({ base_branch: event.target.value })}
          />
        </div>
        {chosen && (
          <FieldGroup legend={t('settings.project.agents.read_repos.legend')} hint={t('settings.project.agents.read_repos.hint')} error={problems.errors.read_repository_ids}>
            {readable.length === 0 ? (
              <p className="text-sm text-muted">{t('settings.project.agents.read_repos.none')}</p>
            ) : (
              <ul className="flex flex-col">
                {readable.map((repo) => (
                  <li key={repo.id}>
                    <Checkbox
                      className="py-1"
                      label={<span translate="no">{repo.full_name}</span>}
                      checked={value.read_repository_ids.includes(repo.id)}
                      readOnly={!canManage}
                      onCheckedChange={(on) => toggleRead(repo.id, on)}
                    />
                  </li>
                ))}
              </ul>
            )}
          </FieldGroup>
        )}
        <div className="flex flex-col gap-1.5">
          {readOnlyReason !== null ? (
            <ReadOnlyValue label={t('settings.project.agents.merge_method.label')} value={t(`settings.project.agents.merge_method.${value.merge_method}`)} reason={readOnlyReason} />
          ) : (
            <>
              <p className={labelClass}>{t('settings.project.agents.merge_method.label')}</p>
              <div>
                <SegmentedControl
                  label={t('settings.project.agents.merge_method.label')}
                  value={value.merge_method}
                  onValueChange={(merge_method) => edit({ merge_method })}
                  options={MERGE_METHODS.map((method) => ({ value: method, label: t(`settings.project.agents.merge_method.${method}`) }))}
                />
              </div>
              {problems.errors.merge_method && <p className="text-sm font-medium text-danger">{problems.errors.merge_method}</p>}
            </>
          )}
          <Measure>
            <span className="text-sm text-muted">{`${t(`settings.project.agents.merge_method.hint.${value.merge_method}`)} ${t('settings.project.agents.merge_method.how')}`}</span>
          </Measure>
        </div>
        <SwitchRow
          title={t('settings.project.agents.merge_up_to_date.title')}
          text={t('settings.project.agents.merge_up_to_date.text')}
          checked={value.merge_up_to_date}
          readOnly={!canManage}
          onChange={(merge_up_to_date) => edit({ merge_up_to_date })}
        />
        <SwitchRow
          title={t('settings.project.agents.merge_dependabot.title')}
          text={t('settings.project.agents.merge_dependabot.text')}
          checked={value.merge_dependabot}
          readOnly={!canManage}
          onChange={(merge_dependabot) => edit({ merge_dependabot })}
        />
        <SwitchRow
          title={t('settings.project.agents.ticket_base_ci.title')}
          text={t('settings.project.agents.ticket_base_ci.text')}
          checked={value.ticket_base_ci}
          readOnly={!canManage}
          onChange={(ticket_base_ci) => edit({ ticket_base_ci })}
        />
        {readOnlyReason !== null ? (
          <ReadOnlyValue
            label={t('settings.project.agents.review_bot.label')}
            value={reviewOptions.find((option) => option.value === value.review_bot_id)?.label ?? nameOf(value.review_bot_id)}
            reason={readOnlyReason}
            hint={t('settings.project.agents.review_bot.hint')}
          />
        ) : (
          <Select
            label={t('settings.project.agents.review_bot.label')}
            hint={t('settings.project.agents.review_bot.hint')}
            value={value.review_bot_id}
            error={problems.errors.review_bot_id}
            options={reviewOptions}
            onValueChange={(review_bot_id) => review_bot_id && edit({ review_bot_id })}
          />
        )}
        <div className="flex flex-col gap-3">
          <SwitchRow
            title={t('settings.project.agents.review_person_prs.title')}
            text={t('settings.project.agents.review_person_prs.text')}
            checked={value.review_person_prs}
            readOnly={!canManage}
            // without a review agent of the project the bot of the strand reviews, and PRs of persons get no review
            reason={value.review_bot_id === NO_BOT ? t('settings.project.agents.review_person_prs.no_reviewer') : null}
            onChange={(review_person_prs) => edit({ review_person_prs })}
          />
          <SwitchRow
            title={t('settings.project.agents.comment_on_pr.title')}
            text={t('settings.project.agents.comment_on_pr.text')}
            checked={value.comment_on_pr}
            readOnly={!canManage}
            onChange={(comment_on_pr) => edit({ comment_on_pr })}
          />
        </div>
      </SettingsCard>

      <ReleaseCard
        value={value}
        stored={link?.repository.id === value.repository_id ? (link?.release ?? null) : null}
        canManage={canManage}
        readOnlyReason={readOnlyReason}
        errors={problems.errors}
        onEdit={(patch, ...paths) => edit(patch, ...paths)}
      />

      <SettingsCard title={t('settings.project.agents.worktree.title')} description={t('settings.project.agents.worktree.description')}>
        <div className="grid grid-cols-2 items-start gap-4">
          <Textarea
            label={t('settings.project.agents.worktree.setup')}
            rows={2}
            spellCheck={false}
            translate="no"
            autoCapitalize="none"
            placeholder={t('settings.project.agents.worktree.none')}
            hint={t('settings.project.agents.worktree.setup_hint')}
            {...area('setup_command')}
          />
          <Textarea
            label={t('settings.project.agents.worktree.stop')}
            rows={2}
            spellCheck={false}
            translate="no"
            autoCapitalize="none"
            placeholder={t('settings.project.agents.worktree.none')}
            hint={t('settings.project.agents.worktree.stop_hint')}
            {...area('stop_command')}
          />
          <Textarea
            label={t('settings.project.agents.worktree.teardown')}
            rows={2}
            spellCheck={false}
            translate="no"
            autoCapitalize="none"
            placeholder={t('settings.project.agents.worktree.none')}
            hint={t('settings.project.agents.worktree.teardown_hint')}
            {...area('teardown_command')}
          />
        </div>
        <Variables rows={value.variables} canManage={canManage} errors={problems.errors} onChange={(rows, ...paths) => edit({ variables: rows }, ...paths)} />
      </SettingsCard>

      <SettingsCard title={t('settings.project.agents.steps.title')} description={t('settings.project.agents.steps.description', { workflow: workflow.name })}>
        <dl className="flex flex-col gap-4">
          {ALL_STEPS.map((step) => (
            <StepRow key={step} step={step} workflow={workflow} />
          ))}
        </dl>
        <p className="max-w-[65ch] text-sm text-pretty text-muted">
          {catalog ? (
            <Link href={workflowLink} className={linkClass}>
              {t('settings.project.agents.steps.edit', { workflow: workflow.name })}
            </Link>
          ) : (
            t('settings.project.agents.steps.reader', { workflow: workflow.name })
          )}
        </p>
      </SettingsCard>

      <SettingsCard title={t('settings.project.agents.brakes.title')} description={t('settings.project.agents.brakes.description')}>
        <div className="grid grid-cols-2 items-start gap-4">
          {(['max_corrections', 'max_conflicts'] as const).map((brake) => (
            <Input
              key={brake}
              label={t(`settings.project.agents.brakes.${brake}`)}
              name={brake}
              inputMode="numeric"
              autoComplete="off"
              value={value[brake]}
              readOnly={!canManage}
              className={cx(!canManage && readOnlyField)}
              hint={t(`settings.project.agents.brakes.${brake}_hint`)}
              error={problems.errors[brake]}
              onChange={(event) => edit({ [brake]: event.target.value })}
            />
          ))}
        </div>
        <SwitchRow
          title={t('settings.project.agents.fresh_correction_session.title')}
          text={t('settings.project.agents.fresh_correction_session.text')}
          checked={value.fresh_correction_session}
          readOnly={!canManage}
          onChange={(fresh_correction_session) => edit({ fresh_correction_session })}
        />
      </SettingsCard>

      <SettingsCard title={t('settings.project.agents.manager.title')} description={t('settings.project.agents.manager.description')}>
        <SwitchRow
          title={t('settings.project.agents.manager.backlog.title')}
          text={t('settings.project.agents.manager.backlog.text')}
          checked={value.manager_backlog}
          readOnly={!canManage}
          onChange={(manager_backlog) => edit({ manager_backlog })}
        />
        <Input
          label={t('settings.project.agents.manager.max_waiting')}
          name="manager_max_waiting"
          inputMode="numeric"
          autoComplete="off"
          className={cx('max-w-40', !canManage && readOnlyField)}
          value={value.manager_max_waiting}
          readOnly={!canManage}
          hint={t('settings.project.agents.manager.max_waiting_hint', { max: WAITING_MAX })}
          error={problems.errors.manager_max_waiting}
          onChange={(event) => edit({ manager_max_waiting: event.target.value })}
        />
      </SettingsCard>

      <SettingsCard title={t('settings.project.agents.models.title')} description={t('settings.project.agents.models.description')}>
        <ModelLabels labels={labels.filter(isModelLabel)} canManage={catalog} />
        <div className="flex flex-col gap-2 border-t border-line pt-4">
          <p className={labelClass}>{t('settings.project.agents.models.per_type')}</p>
          <div className="grid grid-cols-2 gap-x-4 gap-y-3">
            {RUN_TYPES.map((type) => (
              <ModelChoice
                key={type}
                label={runName(type)}
                readOnlyReason={readOnlyReason}
                inherit={inheritText(type)}
                value={value.models[type]}
                error={problems.errors[`models.${type}`]}
                onChange={(model) => edit({ models: { ...value.models, [type]: model } }, `models.${type}`, 'models')}
              />
            ))}
          </div>
          {problems.errors.models && <p className="text-sm font-medium text-danger">{problems.errors.models}</p>}
        </div>
        <div className="flex flex-col gap-2 border-t border-line pt-4">
          <p className={labelClass}>{t('settings.project.agents.efforts.per_type')}</p>
          <p className="text-sm text-muted">{t('settings.project.agents.efforts.hint')}</p>
          <div className="grid grid-cols-2 gap-x-4 gap-y-3">
            {RUN_TYPES.map((type) => (
              <EffortField
                key={type}
                label={t('settings.agents.effort.of_type', { type: runName(type) })}
                readOnlyReason={readOnlyReason}
                inherit={t('settings.project.agents.models.as_bot')}
                value={value.efforts[type]}
                error={problems.errors[`efforts.${type}`]}
                onChange={(effort) => edit({ efforts: { ...value.efforts, [type]: effort } }, `efforts.${type}`)}
              />
            ))}
          </div>
        </div>
      </SettingsCard>

      <SettingsCard title={t('settings.project.agents.instructions.title')} description={t('settings.project.agents.instructions.description')}>
        <Textarea label={t('settings.project.agents.instructions.label')} rows={8} spellCheck placeholder={t('settings.project.agents.instructions.none')} hint={t('settings.project.agents.instructions.hint')} {...area('instructions')} />
        <Measure>
          <span className="text-sm text-muted">{`${t('settings.project.agents.instructions.rules')} `}</span>
          <Link href={paths.settings('agents')} className={linkClass}>
            {t('settings.project.agents.instructions.rules_link')}
          </Link>
        </Measure>
      </SettingsCard>

      {canManage && (
        <SaveBar
          dirty={draft.dirty}
          pending={saving}
          quiet={draft.quiet}
          onReset={() => {
            draft.reset();
            problems.clearAll();
            setNotice(null);
          }}
        />
      )}
    </form>
  );
}

/** The fields of `PUT …/agents` a 422 is shown at. */
const SETTINGS_PLACED = ['review_bot_id', 'instructions', 'models', 'max_corrections', 'max_conflicts', 'fresh_correction_session', 'merge_method', 'merge_up_to_date', 'merge_dependabot', 'ticket_base_ci', 'manager_backlog', 'manager_max_waiting', 'setup_command', 'stop_command', 'teardown_command'];

export function Agents({ project, canManage, readOnlyReason }: ProjectSectionProps) {
  const link = useProjectRepository(project.id);
  const settings = useProjectAgents(project.id);
  const variables = useProjectVariables(project.id);
  const github = useGitHub();
  const workflows = useWorkflows();
  const labels = useLabels();
  return (
    <Loaded queries={[link, settings, variables, github, workflows, labels]} keepData failure={t('settings.project.agents.load_failed')} skeleton={<SettingsSkeleton rows={6} label={t('settings.project.agents.loading')} />}>
      {() => {
        const workflow = workflows.data!.items.find((entry) => entry.id === project.workflow_id);
        /* istanbul ignore next -- a project always has a workflow of the catalog (NOT NULL, restrictOnDelete) */
        if (!workflow) return null;
        return (
          <div className="flex flex-col gap-6">
            <AgentsForm
              project={project}
              canManage={canManage}
              readOnlyReason={readOnlyReason}
              link={link.data ?? null}
              settings={settings.data!}
              variables={variables.data!}
              github={github.data!}
              workflow={workflow}
              labels={labels.data!.items}
            />
            {/* apart from the form: a switch applies at once; only the admins of the project read the servers */}
            {canManage && <McpServers projectId={project.id} />}
            {canManage && <Skills projectId={project.id} />}
          </div>
        );
      }}
    </Loaded>
  );
}
