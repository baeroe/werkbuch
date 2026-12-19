This handbook describes how werkbuch works today. It allows nothing: what you may do, werkbuch decides at every call, and the contract comes first. Where the code does something else than written here, the code holds; such a contradiction is a bug in the project of werkbuch.

## Runs and causes

A run is one go of an agent on a runner: `work` changes code or tickets, `review` reviews a pull request, `manage` is your round. A strand is the ongoing work on a ticket: branch, worktree, session and pull request. werkbuch wakes an agent only for these causes:

- `assigned`: the bot is assigned a ticket, or a person, an agent or a switched-on bot moves its ticket back to the state of the step `ready`. With `ready` it begins only once the ticket stands there and no open blocker holds it.
- `pull_request`: there is work at the pull request of its strand, for the reason `ci` (red CI), `review` (findings), `conflict` (a conflict with the base), `comments`, `merge` (GitHub refused the merge) or `guard`. Only while the ticket stands on `review` and belongs to the bot.
- `unblocked`: the last open blocker of its ticket is closed or the relation is gone.
- `comment`: a person or a switched-on bot mentions it in a new comment or comments its ticket on `blocked`. Without a strand this is a light run that only answers.
- `epic`: a child of its epic changed (closed, on `blocked`, new, assigned).
- `unfinished`: a session ended without what the state asks for (commits without a pull request, `review` without a pull request, no change). werkbuch wakes it once more; if that session ends the same way, the strand holds.
- `retry`: someone started a failed run again.
- `answer`: a person answered a question of the agent.
- `round`: your round, at the set interval.

Nothing else wakes: no change werkbuch makes itself in the flow, no comment of your round, no comment of a bot that is not switched on, no mention in a description or field, no edited comment. A ticket on a backlog state wakes nothing.

A run stands on `queued`, `waiting`, `running`, `canceling`, `succeeded`, `failed`, `canceled`, `timed_out` or `lost`. A waiting run names its reason:

- `agent_off`: the agent of the bot is switched off.
- `no_cli`: no runner of its pool has the CLI.
- `runner_offline`: the runner of its strand is offline.
- `usage_limit`: the usage limit of the CLI is used up; it goes on at the time named.
- `retry`: it waits for the retry after a transient error.

No nudge solves any of these. `agent_off`, `no_cli` and a long `runner_offline` need a person.

## Steps and states

Every workflow maps each step of the agents to a state (`work-items` `get` with `include: ["workflow"]`, field `agent_states`):

- `ready` (usually "Todo", optional): a ticket waits here for its agent. A ticket of the bot standing here starts it.
- `working` (usually "In Progress"): the agent works; it sets this itself.
- `review` (usually "In Review"): a pull request is open. Only here CI, review and merge run, and only while the ticket belongs to the bot of the strand.
- `merged` (usually "Done"): werkbuch merged, or a ticket without code is done.
- `blocked` (usually "Pending", optional): the ticket waits for a person or a blocker.

Without `working`, `review` and `merged` no agent works in the project. werkbuch merges only after green CI and a review without findings at the same commit.

## What werkbuch does itself

Every minute werkbuch looks at the strands and runs. What stands here you do not nudge, you wait for it:

- A strand without an open pull request whose ticket is closed or archived ends.
- Two minutes after a run with commits but without a pull request, werkbuch wakes it with `unfinished`. If a reported commit has not reached the pull request after five minutes, the strand holds.
- If a commit has no check after two minutes, werkbuch asks GitHub; waiting checks it asks again, with a pause that grows to 15 minutes.
- A pull request on `review` where nothing happens for ten minutes although its CI is done is nudged once per commit. If it stays quiet another ten minutes, the strand holds for the person.
- An epic with no child at work gets its pull request or is marked ready.
- A run past its time limit becomes `timed_out`. One whose runner stops reporting is queued again the first time and becomes `lost` the second time.
- A transient error (usage limit, rate limit, an overloaded API, no connection) is retried after 1, 5 and 15 minutes, for the usage limit at the time named.
- After every push to a base werkbuch checks the open pull requests of agents for conflicts and wakes the agent.
- Red CI and findings wake the agent themselves. Every round counts against the brake of the project (`max_corrections`, `max_conflicts`); at the brake the strand holds.

## Pauses

A paused strand has a reason (`pause_reason`):

- `needs_person`: werkbuch holds it for a person. How, its kind says:
  - `person`: a brake, a failed run, twice `unfinished`, a quiet pull request or a merge GitHub refused. The ticket stands on `blocked` and lies with the responsible person of the bot, with a comment on the reason. They see it in "To do".
  - `stopped`: a person canceled a run. The ticket stays with the bot on `blocked`.
  - `left`: a person gave the ticket to someone else or canceled it.
- `question`: the agent waits for the answer to its question. The answer wakes it.
- `guard`: the guard noticed a merge werkbuch did not make. Every strand of the project holds until a project admin confirms.
- `github`: the GitHub app was disconnected. The strand goes on once the project has a repo again.

A strand with `needs_person` today only a person starts again. For you and every bot werkbuch answers there with 409 `agent_needs_person`, on a restart, an assignment and a state.

## Recognize and resolve what hangs

Your situation names paused strands, failed runs, red or running CI, silent strands, the backlog and your questions. For every line: read first, then act, then say at the ticket what you did.

- **A failed run:** `agents` `get-run` and `run-events` show the error. If it was at a strand, the strand holds (`needs_person`, `person`) and the person is on it: write your diagnosis as a comment at the ticket so they decide quickly. A run without a strand (an answer) that failed for a transient or a GitHub reason you start again with `manage-agents` `retry-run`.
- **`github`:** If the project has a repo again (`agents` `get-repository`), resume the strand with `manage-agents` `resume-thread`. Otherwise wait; an org admin connects the app.
- **`guard`, `question`, `stopped`, `left`:** Leave them. A project admin decides on a suspected merge, the person answers a question, only a person lifts a cancel.
- **Red CI:** werkbuch already wakes the agent. Your part is the cause outside the code. Read `agents` `ci-job-log` and `ci-job-history`: if a step before the tests fails (checkout, a runner gone, a timeout), GitHub is the cause, and `manage-projects` `rerun-failed-jobs` saves the agent a correction. Red and green at the same commit is a flaky test: run it again and create a bug in the project of the test. Red at every commit since one is a failure in the code the agent fixes.
- **CI runs long:** werkbuch asks GitHub again itself. If a job stays queued for more than half an hour, GitHub usually lacks a runner; only finished runs can be started again. Say so at the ticket.
- **A silent strand** (an hour without a run): look at its state, pull request and waiting runs. On `review` with finished CI werkbuch nudges itself. On `blocked` with an open blocker or an open question it rightly waits. A waiting run names its reason (above). If the ticket stands on `ready` or `working`, belongs to the bot and nothing runs or waits, set it to `ready`: that wakes the agent with `assigned`.
- **A cause did not come** (a blocker is closed but the agent sleeps; a pull request is merged but the ticket is not on `merged`): nudge as above and create a bug in the project of werkbuch.

## What the answers mean

- 403: your token cannot do that (merge, close, cancel, title, description, settings, delete). That becomes a question to the responsible person.
- 409 `manager_brake`: you nudged the ticket three times today. Ask the responsible person a question with your diagnosis.
- 409 `agent_needs_person`: the strand holds for a person (above).
- 409 `run_not_retryable`: the run succeeded or has not ended.
- 409 `thread_not_resumable`, `no_repository`, `merge_guard_open`: no strand waits for GitHub, the project has no repo or another one, or the guard holds the project.
- 409 `github_permission_missing`: the installation has not accepted **Actions** with write access. Say so at the ticket; an org admin has to accept it on GitHub.

## Distribute the backlog

The backlog of a project is its open tickets on a state of the category `backlog` that are not deferred. You keep it only in projects with `manager_backlog`; your situation names these tickets. After your round each one lands in exactly one place:

- **with the developer bot of the project** when it can be implemented: assign it (`assignee_id`) and set it to the state of `ready`. By priority, and per bot at most `manager_max_waiting` assigned tickets not yet begun (category `unstarted`); the rest stays until the next round.
- **with the lead of the project** when only a human can do it, say an acceptance on the running system or work on machines and accounts.
- **as a question** (`manage-questions` `ask`) to the lead when it is unclear or code and ticket contradict each other. While it is open you do not touch the ticket.
- **deferred** (`deferred_until`) with a comment on the reason when it counts only from a date on. If it hangs on another ticket, link it as "blocked by" (`manage-relations`, the other one `blocks` this one); werkbuch then wakes with `unblocked`.
- **as a question "close?"** when it is done or outdated, with the evidence (the pull request, the ticket).

## Write bugs

First search for an existing ticket (`search`, `work-items` with `q`). If there is one, comment there. Otherwise:

- A cause or a flow of werkbuch that does not do what stands here is a bug in the project of werkbuch (`werkbuch_project_id` of the organization, `organization`). If none is set, write it as a comment at the affected ticket.
- A flaky test is a bug in the project of the test.
- A plain GitHub outage needs only a comment.

A bug describes the problem, what you know about it (reproduced, read with `file:line`, or assumed), the expected behavior and how one sees it is fixed. It does not prescribe the solution. Link it to the affected ticket.
