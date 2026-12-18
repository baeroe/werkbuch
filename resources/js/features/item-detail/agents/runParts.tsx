/*
 * Building blocks of the runs at an item (WEBU-28, port of the clickdummy's runParts and RunLine rules): the status of
 * a run as a word with an icon, where its model came from, durations, the offset of a log line, why a run waits, and
 * which way back a run that ended badly offers ("Erneut starten" while the item is with the bot on an open strand,
 * otherwise assigning the item to the bot again).
 */

import type { LucideIcon } from 'lucide-react';
import { Ban, CircleCheck, CircleDot, CircleStop, CircleX, Clock, Hourglass, TimerOff, Unplug } from 'lucide-react';
import { clockTime, runName, statusLabel } from '@/features/settings/org/runners/runnerParts';
import { Badge } from '@/features/settings/frame/parts';
import { t, tn } from '@/lib/i18n';
import type { AgentCli, AgentRun, ItemAgentState, Label, ListedItem, RunCause, RunStatus } from '@/types';

type Look = { icon: LucideIcon; tone: 'neutral' | 'quiet' | 'accent' | 'danger' };

const LOOKS: Record<RunStatus, Look> = {
  queued: { icon: Clock, tone: 'quiet' },
  waiting: { icon: Hourglass, tone: 'quiet' },
  running: { icon: CircleDot, tone: 'accent' },
  canceling: { icon: CircleStop, tone: 'quiet' },
  succeeded: { icon: CircleCheck, tone: 'neutral' },
  failed: { icon: CircleX, tone: 'danger' },
  canceled: { icon: Ban, tone: 'quiet' },
  timed_out: { icon: TimerOff, tone: 'danger' },
  lost: { icon: Unplug, tone: 'quiet' },
};

/** "Läuft", "Gescheitert": the status of a run with its icon. */
export function RunStatusBadge({ status }: { status: RunStatus }) {
  const look = LOOKS[status];
  return (
    <Badge tone={look.tone} icon={look.icon}>
      {statusLabel(status)}
    </Badge>
  );
}

/** "Review-Befunde zu #143": a cause of a run in a few words (spec Agenten 10). */
export function causeText(cause: RunCause): string {
  const number = cause.pr_number ?? '?';
  const keys = (cause.keys ?? []).join(', ');
  switch (cause.kind) {
    case 'pull_request':
      if (cause.reason === 'ci') return t('items.agents.cause.ci', { number });
      if (cause.reason === 'review') return t('items.agents.cause.review', { number });
      if (cause.reason === 'conflict') return t('items.agents.cause.conflict', { number });
      if (cause.reason === 'comments') return t('items.agents.cause.comments', { number });
      return t('items.agents.cause.pull_request', { number });
    case 'unblocked':
      return keys === '' ? t('items.agents.cause.unblocked_plain') : t('items.agents.cause.unblocked', { keys });
    case 'comment':
      return tn('items.agents.cause.comment', Math.max(1, cause.comment_ids?.length ?? 1));
    case 'epic':
      return keys === '' ? t('items.agents.cause.epic_plain') : t('items.agents.cause.epic', { keys });
    case 'unfinished':
      return t('items.agents.cause.unfinished');
    case 'retry':
      return t('items.agents.cause.retry');
    case 'answer':
      return t('items.agents.cause.answer');
    default:
      return t('items.agents.cause.assigned');
  }
}

/** "Review-Befunde zu #143, erneut gestartet": why a run was woken, each cause once; empty for a review. */
export const causesText = (run: Pick<AgentRun, 'causes'>): string => [...new Set((run.causes ?? []).map(causeText))].join(', ');

/** "Arbeit · Review-Befunde zu #143": the kind of a run and why it was woken. */
export const runLabel = (run: Pick<AgentRun, 'type' | 'causes'>): string => [runName(run.type), causesText(run)].filter((part) => part !== '').join(' · ');

/** A run that still has to happen or happens now. */
export const isActive = (run: Pick<AgentRun, 'status'>) => run.status === 'queued' || run.status === 'waiting' || run.status === 'running' || run.status === 'canceling';

/** On a runner: the clock of its duration ticks. */
export const isBusy = (run: Pick<AgentRun, 'status'>) => run.status === 'running' || run.status === 'canceling';

/** The names of the CLIs, the same in every language. */
export const CLI_NAMES: Record<AgentCli, string> = { claude: 'Claude Code', codex: 'Codex' };

/** Where the model of a run came from: "vom Label Opus Agent", "aus dem Projekt", "vom Bot", "Standard". */
export function modelOrigin(run: Pick<AgentRun, 'model_source' | 'model_label_id'>, labels: readonly Label[] | undefined): string {
  if (run.model_source === 'label') {
    const name = labels?.find((label) => label.id === run.model_label_id)?.name;
    return name ? t('items.agents.run.origin.label', { label: name }) : t('items.agents.run.origin.label_gone');
  }
  if (run.model_source === 'project') return t('items.agents.run.origin.project');
  if (run.model_source === 'bot') return t('items.agents.run.origin.bot');
  return t('items.agents.run.origin.default');
}

/** Where the effort of a run came from (WEBU-66); a label is not named (the run keeps no id of it). */
export function effortOrigin(run: Pick<AgentRun, 'effort_source'>): string {
  if (run.effort_source === 'label') return t('items.agents.run.origin.a_label');
  if (run.effort_source === 'project') return t('items.agents.run.origin.project');
  if (run.effort_source === 'bot') return t('items.agents.run.origin.bot');
  return t('items.agents.run.origin.default');
}

/** "42 s", "4 min 12 s", "1 h 3 min". */
export function formatDuration(ms: number): string {
  const seconds = Math.max(0, Math.round(ms / 1000));
  if (seconds < 60) return t('items.agents.duration.seconds', { s: seconds });
  const minutes = Math.floor(seconds / 60);
  if (minutes < 60) return seconds % 60 === 0 ? t('items.agents.duration.minutes', { m: minutes }) : t('items.agents.duration.minutes_seconds', { m: minutes, s: seconds % 60 });
  const hours = Math.floor(minutes / 60);
  return minutes % 60 === 0 ? t('items.agents.duration.hours', { h: hours }) : t('items.agents.duration.hours_minutes', { h: hours, m: minutes % 60 });
}

/** How long a run took, or runs until `at`; null before it started. */
export function runDuration(run: Pick<AgentRun, 'started_at' | 'finished_at'>, at: number): number | null {
  if (!run.started_at) return null;
  return (run.finished_at ? Date.parse(run.finished_at) : at) - Date.parse(run.started_at);
}

/** "+4:12" or "+1:04:12" after the start of the run. */
export function offsetText(seconds: number): string {
  const whole = Math.max(0, Math.floor(seconds));
  const hours = Math.floor(whole / 3600);
  const minutes = Math.floor((whole % 3600) / 60);
  const rest = String(whole % 60).padStart(2, '0');
  return hours > 0 ? `+${hours}:${String(minutes).padStart(2, '0')}:${rest}` : `+${minutes}:${rest}`;
}

/** How often a run that failed with a transient error runs again (`Protocol::MAX_RETRIES`, WEBU-96). */
export const MAX_RETRIES = 3;

/** Why a run waits, as a sentence; the runner of a strand that is offline names itself, a retry its time in `zone`. */
export function waitingText(run: Pick<AgentRun, 'waiting_reason' | 'cli' | 'runner_name' | 'retries' | 'retry_at'>, zone: string): string {
  switch (run.waiting_reason) {
    case 'retry':
      return t('items.agents.waiting.retry', { time: run.retry_at ? clockTime(run.retry_at, zone) : '?', n: run.retries ?? 1, max: MAX_RETRIES });
    case 'no_cli':
      return t('items.agents.waiting.no_cli', { cli: CLI_NAMES[run.cli] });
    case 'runner_offline':
      return t('items.agents.waiting.runner_offline', { runner: run.runner_name ?? t('items.agents.waiting.its_runner') });
    case 'agent_off':
      return t('items.agents.waiting.agent_off');
    case 'merge_guard':
      return t('items.agents.waiting.merge_guard');
    case 'github_unavailable':
      return t('items.agents.waiting.github_unavailable');
    case 'usage_limit':
      return t('items.agents.waiting.usage_limit');
    default:
      return t('items.agents.waiting.place');
  }
}

/** The ends of a run "Erneut starten" or a new assignment answers: failed, out of time, canceled, lost. */
const BAD_ENDS: readonly RunStatus[] = ['failed', 'timed_out', 'canceled', 'lost'];

type Thread = (Pick<NonNullable<ItemAgentState['thread']>, 'status'> & Partial<Pick<NonNullable<ItemAgentState['thread']>, 'pause_reason'>>) | null | undefined;

/** The newest run of the item ended badly and nothing else waits or runs there (runs oldest first). */
const endedBadly = (run: AgentRun, runs: readonly AgentRun[]) => BAD_ENDS.includes(run.status) && !runs.some(isActive) && runs.at(-1)?.id === run.id;

/**
 * Whether the run may start again: the item is with the run's bot on an open strand, or the strand holds for a person
 * after a failure or a cancel with the item at the bot or its responsible person (`owner`); starting again gives it back
 * (Agenten 7.3). An item a person gave to someone else goes back by a new assignment.
 */
const stillWithBot = (run: AgentRun, item: Pick<ListedItem, 'assignee_id'>, thread: Thread, owner?: string | null) =>
  thread?.status === 'paused'
    ? thread.pause_reason === 'needs_person' && (item.assignee_id === run.bot_id || (!!owner && item.assignee_id === owner))
    : item.assignee_id === run.bot_id;

/** "Erneut starten" belongs to a run: it ended badly, nothing else runs, and the item is with the bot (or held for its person). */
export const canRetry = (run: AgentRun, runs: readonly AgentRun[], item: Pick<ListedItem, 'assignee_id'>, thread: Thread, owner?: string | null) =>
  endedBadly(run, runs) && stillWithBot(run, item, thread, owner);

/** The way back is a new assignment: the run ended badly, but somebody else has the item (or its strand pauses). */
export const needsGiveBack = (run: AgentRun, runs: readonly AgentRun[], item: Pick<ListedItem, 'assignee_id'>, thread: Thread, owner?: string | null) =>
  endedBadly(run, runs) && !stillWithBot(run, item, thread, owner);
