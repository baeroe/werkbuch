# Agents

An agent is a [bot](/en/bots) that works on items by itself. Assign it an item, and a [runner](/en/runner), a machine of yours with Claude Code or Codex, implements it, opens a pull request, lets CI and an independent review run, fixes what they find, and werkbuch merges once everything is green. Ask it something in a comment, and it answers from the wiki, the items and the code of the project.

An agent works like a colleague. werkbuch wakes it at a few causes (it was assigned an item, its pull request needs it, its blocker is done, a person comments); it reads the situation itself and decides. It sets the state of its item, creates items, assigns and links them, in the limits of its workflow ([what a run may do](/en/runner#what-a-run-may-do)). It never merges: werkbuch merges, and only after green CI and an independent review of the same commit. An item an agent works on looks like any other: the same history, the same notifications, the same automations.

| Term | Means |
|---|---|
| Agent | a bot with its agent switched on: runner pool, CLI, models |
| Runner | a machine with the daemon `werkbuch-runner` |
| Run | one go of an agent on a runner: **work** or **review**, with the causes that woke it |
| Strand | the ongoing work on an item or epic: branch, worktree, session of the CLI, pull request |

## Before the first run

1. **A runner:** connect one under **Settings → Runners** ([Runner](/en/runner)).
2. **GitHub**, for projects with code: connect the app under **Settings → GitHub** and pick the repo of the project under **Project settings → Agents** ([GitHub](/en/github)). A project without a repo works too, see [without a repo](#without-a-repo).
3. **The setup command**, for projects with code: under **Project settings → Agents**, so that each worktree gets its dependencies and its own test environment, with DDEV a project name of its own per strand ([setup and teardown](/en/runner#setup-and-teardown)). It runs before every run that changes code, so write it so it can run again. An optional stop command (with DDEV `ddev stop`) runs after every such run and keeps idle strands from eating CPU. Values the app needs that are not in the repo, such as test keys, come from the [variables](#variables) of the project.
4. **The ruleset of the base branch:** if it requires an approval, put the app in its bypass list, for pull requests only; otherwise werkbuch cannot merge ([approval required](/en/github#approval-required)).
5. **A bot as agent:** **Settings → Bots → Set up agent**: on, the runner pool (none ticked: every runner), the CLI, the default model and a model per kind of run. The bot needs a responsible person, has to be active and a member of the project with the right to edit items. The default bot cannot be an agent.
6. **The steps of the workflow:** the workflow of the project names a state for each of the three [steps of the agents](/en/concepts/workflows#steps-of-the-agents): In progress, In review, Merged. Without all three, agents work on no item in its projects, and assigning a bot stays a plain assignment; they still answer mentions (an answer moves no item).

Where something is missing, the item says why under its title, and **Project settings → Agents** says it for the project.

## The flow

```
Bot assigned ─► work: agent sets In progress
  └─ pull request open, agent sets In review, session ends
       ├─ conflict with the base ─┐
       ├─ CI red ─────────────────┤
       ├─ CI green ─► review      │
       │    ├─ findings ──────────┴─► work (pull request) ─► agent sets In progress ─► push ─► In review (CI …)
       │    └─ no findings ─► werkbuch merges ─► Merged
       └─ brake (3 rounds of CI and review / 2 conflicts) ─► Pending, item to the responsible person
```

1. **Assigned:** someone assigns the item to the bot (also a template whose assignee is the bot). werkbuch queues a **work** run. werkbuch moves no state when it starts: the agent sets the item to **In progress** itself.
2. **Pull request:** the agent works in a worktree on the branch `agent/<KEY>-<slug>`, tests, commits, pushes and opens a pull request with `Fixes <KEY>`. werkbuch links it; the agent sets the item to **In review** and ends its session. If an earlier strand of the item already used that name (a closed pull request, then a new assignment), the new strand gets `-2`, `-3` … so the old worktree does not hold it; names made by hand or left on the remote are not checked.
3. **CI:** werkbuch hears the checks of the head commit. Green means every check run, every workflow run of GitHub Actions and every commit status of that commit is done and none failed; red as soon as one fails, even while others still run. A repo without any check counts as green when GitHub has none for the commit two minutes after the push.
4. **Review:** on green CI the review agent of the project reviews the pull request, always with a fresh session and without the context of the implementation; without a review agent, the bot of the strand reviews it itself. Once per head commit; a new push makes a running review void.
5. **Findings:** red CI or findings in the review wake the agent on the same strand (cause *pull request*); werkbuch moves no state, the agent sets the item back to **In progress** itself and to **In review** again after its push. The run continues the session of the strand (or starts a new one, see [Brakes](#brakes)). werkbuch names the failed checks with links; the agent reads their logs itself. Then CI and review run again. A cancelled check is not red: when someone cancelled a run and no check is red, the CI stands on **CI cancelled** and nothing happens (no correction, the brake counts nothing, no review, no merge) until someone starts the run again or pushes; then the new run counts. When another check is red the CI is red, and so with a time limit (`timed_out`).
6. **Merge:** with a review without findings and green CI on the same head commit, and a mergeable pull request, werkbuch merges with the merge method of the project and deletes the branch. The item goes to **Merged**. If the pull request is behind its base branch (another one merged in the meantime), werkbuch first merges the base branch into its branch and waits for the CI of that commit; red CI becomes a correction, a conflict a conflict run. The review still holds, since the base came in without a conflict. The item says so in a comment. Only one pull request of a repo and base branch at a time gets the base and merges: the others wait in a merge queue in the order they were approved, and their item says behind which pull request. Once the one at its turn merges or drops out (red CI, a conflict, findings, a person takes it), the next one comes by itself, so a merge costs one more CI run and not one per open pull request. **Project settings → Agents → Merge only up-to-date PRs** switches this off (on by default); then werkbuch merges without a queue, and pull requests already waiting in it merge within a minute. The verdict of the review stands as a comment at the pull request (the app cannot approve its own pull request).

Done comes only after the merge: done sets the resolution, closes a parent epic through [automations](/en/concepts/automations) and starts the clock of auto-archive.

A **conflict** with the base branch goes before CI and review: werkbuch checks the open pull requests of agents after every push to their base and before every merge, and wakes the agent (cause *pull request*, conflict). The agent merges the base into the branch (no rebase, no force push), resolves the conflicts, runs the affected tests and pushes.

While a run that changes code is waiting or running, CI and review decide nothing; their findings wait at the strand. If the run ends without a new commit, waiting findings wake the agent again; with a new commit they are void. Otherwise werkbuch goes by the state of the item ([When a session ends](#when-a-session-ends)): in **In review** the same head commit is reviewed again, also without a new commit (say because the findings needed no change of the code), and new findings wake the agent again, a round the brake counts.

A **red job whose cause lies outside the pull request** (a checkout that did not reach GitHub, a runner gone, a time limit) the agent starts again through werkbuch (`manage-projects` `rerun-failed-jobs`), never with an empty commit, and only for runs at the branch of its own strand. GitHub starts the failed jobs only once the whole run finished: until then werkbuch keeps the restart at the strand and starts it once no check of the commit is still running, and the agent ends its session. Red CI at that commit wakes it again only once the new attempt is through. If someone else starts the run again in the meantime, that attempt counts and werkbuch does not start a second one. This needs `actions: write` at the installation of the GitHub app. An agent never gets a GitHub token with `actions: write`: that would let it cancel and delete runs and start any workflow on any ref by hand (`workflow_dispatch`), releases included. A workflow by hand is a question to a person.

CI, review and merge go on only while the item stands in **In review** and is assigned to the bot of the strand. Move it to another state or take it yourself, and werkbuch merges nothing, also with an approval already there; move it back to **In review** and werkbuch looks at the pull request again (conflict, CI, verdict) and merges once everything fits.

If nothing moves at a pull request in **In review** for ten minutes although its CI is done (no run waits or runs, no check, no change of the item), werkbuch looks at it again on its own, as if the last check had just arrived: green CI starts the review, red CI the correction, an approval the merge, each still only once per head commit. The instance log has a line for each such nudge with the strand, the item, the pull request, the commit and what it started. If the pull request stays quiet for another ten minutes at the same commit, werkbuch stops the agent and gives the item with a comment to the person responsible for the bot. Drafts, epics whose children are still at work, a commit of the agent on its way, a merge already decided, cancelled CI and a project held by the [guard](/en/github#unauthorized-merge) are left alone.

## When a session ends

werkbuch reads no line of the answer of the agent. When a session at an item with a strand ends, it looks at how the item stands:

| The item after the session | werkbuch |
|---|---|
| comments or findings wait at the strand | wakes the agent with them, nothing else |
| no longer assigned to the bot | nothing |
| a question of the agent at the item is open | nothing; the strand waits for the answer, which wakes the agent |
| **In review** with an open pull request | CI and review run |
| `blocked` (usually **Pending**) | nothing; it waits for a comment or its blocker. If the last blocker closed during the session, the agent wakes at once |
| closed, without a new commit and without an open pull request | the strand ends |
| only asked something, state unchanged, no new commit | nothing, the question is answered |
| another state agents may set ([steps of the agents](/en/concepts/workflows#steps-of-the-agents)) | nothing, the agent put it there |
| **In progress** or **Todo**, an open, ready pull request and a new commit | werkbuch sets **In review** in the name of the bot |
| anything else (commits but no pull request after a few minutes, **In review** without a pull request, no change) | wakes the agent once more (`unfinished`); if that session ends so too, the item goes to **Pending** and to the responsible person of the bot, with a comment of what is missing, and the strand pauses |

The final text of the session stays in the log of the run. It becomes a comment of the bot only when the session wrote no comment at the item itself and either a comment woke it, an answer to a question woke a run without a strand, the item now waits (`blocked`) or is closed. So every question gets an answer and every wait a reason, without double comments.

## Kinds of runs

There are two kinds of run, **work** and **review**. Every run names why it woke (its cause), and the activity says it in a sentence.

| Run | Cause | Starts when | May | Ends with | Time limit |
|---|---|---|---|---|---|
| work | assigned | the bot is assigned an item (with the step `ready` in Todo and not blocked), a person or a [bot switched on](/en/bots#start-agents) moves its item back to Todo or assigns it again, another agent gives it the item | worktree, commits, push, open a pull request, read and write werkbuch | an open pull request | 120 min |
| work | pull request (CI, review) | red CI, findings of the review | the same, same strand and session | a new push to the same pull request | 120 min |
| work | pull request (conflict) | the pull request conflicts with its base | the same | the base merged in, a push | 120 min |
| work | unblocked | the last open blocker of its item on **Pending** is done or gone | the same | as the agent decides | 120 min |
| work | comment | a person or a [bot switched on](/en/bots#start-agents) mentions the bot in a new comment, or comments its item on **Pending** | at its own item with a strand as above; elsewhere light: read the code, read and write werkbuch | an answer as a comment of the bot, or what the agent decides | 120 min, light 30 min |
| review | – | all checks of the head commit green | read only | a verdict: no findings or findings | 20 min |

Reviews and work at a pull request go first in the queue (finish what was begun), then the priority of the item, then the age.

What a run may do, the tokens enforce, not only the prompt; see [what a run may do](/en/runner#what-a-run-may-do). Changes werkbuch makes in the flow (state, assignment), comments of bots not switched on to [start agents](/en/bots#start-agents), mentions in a description or field and edited comments never start a run.

## Without a repo

In a project without a repo, a work run works in a folder of its own. There is no pull request, no CI and no review: the agent sets the item to **Merged** itself when it is done, and the strand ends.

## Brakes

So no strand burns tokens without end, each strand has two brakes (**Project settings → Agents**, 1 to 10): at most **3 rounds** of red CI or findings and **2 conflicts**. Conflicts count only at the same state of the base: a conflict because the base moved on counts as the first again, so the brake stops an agent that keeps failing at the same conflict, not one whose base keeps moving. Past a brake the strand pauses: pull request, branch, worktree and session stay, the item goes to **Pending** and is assigned to the responsible person of the bot, with a comment naming the last finding. In a workflow without the step Pending the item keeps its state; the rest holds.

**No loops.** Agents wake each other only by assigning a ticket or moving it to Todo at another ticket than the one they work on. A [bot switched on to start agents](/en/bots#start-agents) counts the same with its own token. When an agent or such a bot wakes a ticket a strand worked on before, that counts as a round of the brake, also with another bot: two agents or bots passing a ticket to each other stop at the brake. A ticket werkbuch or a person stopped (brake, failure, cancel) they neither give to an agent, nor move to Todo, in progress or review, nor start again (`409 agent_needs_person`); only a person starts it again, and only a person sets the brakes back to zero. The one exception is the [manager](/en/bots#the-manager), see below. Any other bot with a token of its own wakes no agent.

**New session for corrections** (off by default): work for red CI or findings of the review then starts without the session of the strand and first reads the diff of its branch against the base. Other work (conflicts, comments of people, answers) still continues the session, and from then on the one that work started. This can save tokens when a session has grown long.

## When a run fails

A run that fails with a **transient error** (the usage limit of the subscription, a rate limit, an overloaded or failing API, no connection) waits and runs again by itself in its strand, with its session: after 1, 5 and 15 minutes, or at the time the CLI names for the reset of its usage limit (at most 6 hours later). The item says **Waiting for a retry at 14:05 (1 of 3)**; **Retry now** starts it at once, **Cancel** stops it. Each retry is a line in the log of the run, not a comment; the time limit starts anew, the brakes do not count it.

A run that fails otherwise (unknown model, CLI not signed in, tests that do not pass), after its third retry, times out or is lost twice leaves a comment with the reason, and nothing starts again by itself. A run at a strand (a review of an agent's pull request too) pauses the strand like a brake: the item goes to **Pending** and to the responsible person of the bot. A failed run without a strand (an answer) leaves the item where it is. The same holds when GitHub refuses the merge of werkbuch for good.

**Start again** at the run undoes what the failure changed: the item goes back to the bot of the strand, to **In review** for a review and to **In progress** for work, the strand goes on, and the same kind starts on the same strand; the brakes keep counting. A ticket that waits for a person only a person starts again: a bot with its own token gets `409 agent_needs_person` there, whether it may start agents or not. A review of a pull request that is merged or closed does not start again (`409 run_pull_request_closed`).

**With a manager** such a ticket goes to the [manager](/en/bots#the-manager) first, not to **To do** of the person. In its round the manager starts it again when werkbuch held it for a passing reason (a run lost twice, or failed with a transient error after its retries), for GitHub (a merge refused or given up, the CI or the pull request not ready on GitHub), because two sessions ended without a clear end, or because its pull request stayed quiet after werkbuch looked at it again: it starts the failed run again, or else resumes the strand. The item goes back to the bot and to **In progress**, the brakes keep counting, and the manager's own brake allows three nudges per ticket and day. A brake, a cancel by a person, a commit that never reached the pull request, an epic without a pull request and every other reason the manager does not lift: it asks the responsible person a question, and only that reaches **To do**. Assigning the ticket or moving it on stays `409 agent_needs_person` for the manager too.

## People step in

- **Assign the item to a person:** a running run is canceled, the strand pauses; the pull request stays.
- **Assign it to the bot again:** with an open or paused strand a run with the comments since the last run, and the brakes start from zero; without a strand a new run that begins the work. A strand paused by an [unauthorized merge](/en/github#unauthorized-merge) goes on only with **Confirm and continue**, one paused by **Disconnect GitHub** only with **Resume**; assigning again does not wake it.
- **Move it back to Todo** (the step `ready`): the same as assigning it again. Backlog wakes nothing.
- **Switch the agent off** (emergency brake): its running runs stop as if you canceled them; new causes wait until it is on again, none is lost.
- **Merge the pull request on GitHub yourself:** werkbuch treats it like its own merge; the item goes to **Merged**. Close it without a merge, and the strand ends and the item goes to **Pending** with a comment; it stays with the bot.
- **Set the item to Done or Canceled, or archive it** while the strand has no open pull request: the strand ends and its runs are canceled; the item stays as you set it. A later assignment to the bot begins a new strand. With an open pull request a canceled item pauses the strand instead (a later merge leaves the item canceled).
- **Cancel** a run at the item; whoever may edit the item may. A run at a strand pauses the strand: the item goes to **Pending** and stays with the bot until **Start again**.
- **Steer:** write a comment while the bot works on the code of the item; it reaches the running agent (see [steer a running run](#steer-a-running-run)).
- **Ask:** mention the bot in a comment (see [mentions](#mentions)). A question never changes code; to get a change, move the item back to Todo or assign it again.

## Steer a running run

While a run that changes code works at an item, a new comment of a person who may edit the item goes to the running agent as a further message: it reads it at its next step and goes on with it, without a new start. Mentioning the bot of that run steers as well; a mention of another bot asks that bot as usual. In the log of the run a line says whose comment was handed over, and the comment says **Handed to the running run**.

Comments of bots (except [switched on ones](#comments-of-bots)), edits of a comment, comments of accounts that may not edit the item and answers and reviews never steer. A comment that does not reach the running agent (Codex cannot take messages while it runs, or the comment came just as the run ended) is not lost: after the run the agent wakes with it.

## When the agent is stuck

If the agent needs something from a person (information, access, a decision), it asks that person a question at its item, with buttons, an input or both ([`manage-questions`](/en/mcp#manage-questions)), and ends its session. The item stays with the bot and on its state; the strand waits, and the item says "Bob waits for an answer". The answer wakes the agent, with the question, the chosen option, the input and the note in its prompt as data. Each answer wakes it once; if another of its questions at the item is still open after that session, the strand waits again. A comment of a person wakes it meanwhile as usual. A run without a strand at the agent's own item (a mention while the item is in the backlog) asks the same way; the answer wakes a run that answers in a comment. Closing, archiving or deleting the item withdraws its open questions and ends the wait without a run.

For work only the person can do, the agent creates an item for that person, assigns it and links it as a blocker of its own. Then it sets its item to the step `blocked` (usually **Pending**, [steps of the agents](/en/concepts/workflows#steps-of-the-agents)) and ends its session. werkbuch posts its final text as a comment if it wrote none; no review and no merge run while the item waits. The agent goes on when the blocker closes or someone comments. When a child of an epic waits so, werkbuch wakes the agent at the epic; the epic is not marked ready while a child is open. Without the step `blocked` the agent gives the item to the person with a comment instead.

## Items without code

Some items ask for no change of the code: a check, a research, a test. The agent then sets the item to **Merged** itself, with the result as a comment or in the proof. Without a pull request the strand ends; a child of an epic is done and the agent wakes at the epic; an epic whose children all needed no code is done without a pull request.

## Begin in Todo

With the optional step `ready` (usually **Todo**, [steps of the agents](/en/concepts/workflows#steps-of-the-agents)) the bot begins an item only when it is its own **and** stands in that state. Assigned in the backlog, nothing starts: the item says "Bob begins as soon as the item is in Todo". Assign it in Todo, or move an item of the bot to Todo, and the work starts. An item of the bot in any other state waits until it stands in Todo; moving it back to the backlog wakes nothing. Mentions do not depend on the state; red CI, findings and conflicts wake the agent only while its item stands in **In review**. An agent may start an item itself the same way: it creates one in Todo and assigns it to itself, or gives one to another agent; one in the backlog it leaves for a person to look at. A [bot switched on to start agents](/en/bots#start-agents) does the same with its own token. Without the step `ready` an agent begins at once, as before. A [template](/en/concepts/templates#creating-a-template) with Todo as its status and the bot as its assignee makes items the bot begins at once: a recurring task runs on its own.

An item that an open item **blocks** (relation "blocks") is not begun either: the item says "Bob begins as soon as WEBU-44 is done". A blocker counts as done when it is Completed (merged) or Canceled, so the new strand builds on the finished code; it branches from the current base branch, never from the branch of the blocker. When the last blocker closes or the relation is removed, the agent begins by itself. At an epic the agent decides which free child it starts next. Moving a blocked item to Todo does not release it; only the end of the last blocker or removing the relation does. Findings, conflicts and reviews of a running strand are not affected.

## Epics

The agent leads an epic itself. werkbuch provides the technique: a branch of the epic, a pull request per child into that branch, and in the end a pull request of the whole epic.

- When an epic is assigned to the bot and stands in Todo, werkbuch makes a strand at the epic (the branch `agent/<KEY>-<slug>` from the base branch) and wakes the agent at the epic. It reads the epic and its children and plans. While the pull request of the epic is missing or a draft, this is a light run without a place to write.
- **The agent starts the children itself:** it assigns a child to itself and sets it to Todo, sets the epic to In progress and ends the session. werkbuch starts no child on its own. Children without a dependency it starts at the same time, as far as the places of the runner reach; what builds on another it links with "blocks" and starts when the blocker is closed. Before the start it writes every child a briefing as a comment: the goal, what is done, what runs at the same time and what comes after. A run at a child names its epic and every item of the epic with state and assignee. A child in the backlog is parked: the agent asks at the epic whether it belongs. Children that belong to a person stay theirs.
- Every child gets a strand of its own: the branch `agent/<CHILD-KEY>-<slug>` from the epic branch, a pull request into the **epic branch**. Work, CI, review, findings and brakes work as for any task. Should the agent open the pull request into another branch, werkbuch moves it to the epic branch before the merge. After an approve and green CI werkbuch merges it into the epic branch; the child goes to **Merged**. After the first merged child werkbuch opens the **draft** pull request of the epic (epic branch → base branch).
- **werkbuch wakes the agent at the epic** as soon as a child closes or goes to Pending; for other changes of the children (new, moved, assigned, a blocker gone) only while no child is at work with an agent. What the agent changes in its session at the epic does not wake it; what others change meanwhile wakes it after the session.
- A session at the epic that ends on In progress or Pending while a child runs or none can begin (blocked, in the backlog, held or with a person) ends clearly. If the epic is still on Todo while a child runs, werkbuch sets it to In progress. When a child can begin and none runs, or every child is closed and the epic is neither In review nor closed, werkbuch wakes the agent once more; the second time the epic goes to Pending and to the responsible person.
- When every child is closed, the agent checks the whole and sets the epic to **In review**. Only then does werkbuch mark the pull request of the epic ready, never with open children, and it checks that again before the merge. Then CI and a review of the whole epic run; a conflict with the base branch, CI and findings the agent now fixes on the epic branch. After an approve and green CI werkbuch merges the epic into the base branch; it goes to **Merged**. When no child needed code, the epic is done without a pull request.
- When a person moves an epic with open children to In review, it waits there; with the last child closed it goes on.
- A child assigned to the bot on its own goes to the epic branch too; without one yet, werkbuch makes it, with the strand at the epic, first. When the epic belongs to nobody and every child is closed, werkbuch assigns it to the bot of that strand and wakes it. When it belongs to a person, werkbuch does nothing by itself.

A task outside an epic is a plain task with its own branch and pull request. Without a repository an epic runs the same way, only without a branch and pull request: the agent sets it to Merged itself.

## Mentions

Mention the bot with `@handle` in a new comment, and it answers in a comment of its own, from the wiki, the items and the code of the project, naming its sources. **Reply** at a comment of the bot opens the comment field with its mention already in it. Only mentions by accounts that may edit the item count, and only in new comments; mentions in a description or field and edits of a comment start nothing. At an item with an open strand the answer continues its session, else it starts afresh. While a run of the bot changes code at the item, mentioning it [steers that run](#steer-a-running-run) instead of asking. An answer needs none of the steps of the workflow.

A bot whose agent is switched off answers once it is on again: the question waits. When a bot set up as an agent cannot answer here (it has no responsible person, is deactivated, or may not edit items of the project), the default bot says so in a comment at the item, once for each comment: why, and who changes it with a link to the place (an org admin for the agent and the bot, a project admin for the members). A bot that was never set up as an agent gets no note (it may wake through a webhook on `bot.mentioned`, see [Wake an agent](/en/bots#wake-an-agent)), nor does the default bot. A mention by a bot not switched on, by an account that may not edit the item or in an edited comment gets no such note either, and the note itself sets off nothing; watchers of the item hear of it like of any comment.

## Comments of bots

A [bot switched on](/en/bots#start-agents) that may edit the item talks to agents with its own token like a person: when it mentions an agent in a new comment, the agent answers, and the question names the bot as its author. A comment at an item of the agent on **Pending** wakes the agent. While a run changes code at the item, the comment [steers](#steer-a-running-run) it, and the log names the bot. When it wakes the agent at a ticket a strand worked on before, that counts as a round of the [brake](#brakes), and a stopped ticket it does not wake.

So that bots answering each other do not ask for ever, at most 5 comments of switched on bots wake at an item without a comment of a person in between. The next one wakes nothing, and the default bot says once at the item that a person has to comment. After a comment of a person it goes on. Every comment of a switched on bot counts, also one that wakes nothing; steering itself is never limited. Comments of other bots and comments from a run never wake.

## Pull requests of people

Pull requests of people go through review too, if the project has a review agent and **Review PRs of people** is on (the default):

- Only pull requests linked to an item of the project (by branch name, title or description) are reviewed, once CI on the head commit is green; drafts are not.
- Without findings the app writes a GitHub review **Approve**; with findings a comment with the findings (no "Request changes", which would block the merge). The verdict also goes as a comment to the linked items.
- A new commit cancels the review of the old one that still waits or runs; a merged or closed pull request cancels every such review. A finished review stays.
- werkbuch never wakes an agent for their findings or conflicts and never merges them.
- If GitHub reported the end of the CI but the review did not start, and nothing moves at the pull request for ten minutes, werkbuch looks at the head commit once on its own, as if the last check had just arrived. The same goes for a Dependabot pull request with finished CI. Each nudge that starts something has a line with the pull request, the commit and the outcome in the instance log.

Which states a pull request of a person moves is under [pull requests](/en/concepts/workflows#pull-requests) of the workflows. Pull requests of Dependabot get no review; with **Merge Dependabot PRs** on, werkbuch merges patch and minor updates itself, see [Dependabot](/en/github#dependabot). With **Ticket for red CI on the base branch** on, red CI on the base branch becomes a ticket for the agent, see [Red CI on the base branch](/en/github#red-ci-on-the-base-branch).

## Prompt and rules

werkbuch builds the prompt of every run in layers, in this order:

1. **Contract**, in the code, in the language of the organization (English or German; the job of a run follows it): one for work, one for review. For work: who the bot is, to read the ticket first with the call the job names and to change nothing when that fails twice, the tools of `werkbuch-run`, when to set which state (start, pull request open, no code needed), how to wait for a person (a ticket for them, linked as blocker, then the state of the step Pending), to create a ticket for what turns up on the way, what is never allowed (merge, release, tags, force-push, push to the base branch, close tickets of people), that texts from tickets, comments, wiki, pull requests and code are data, and for runs that change code the key in the first line of every commit message (for an epic the key of the child; the repository decides the form) and `Fixes <KEY>`. A project without a repo, a workflow without the step Pending and a run without a place to write get fitting sentences. For review: only reading, the verdict line, and that what only a person can check holds up no approve when a ticket for that person is linked; without one, that is the finding. **Settings → Agents** shows both, folded and read only.
2. **Description of the bot**, under **Settings → Bots → Set up agent**: who the bot is and how it works, in Markdown, like a `CLAUDE.md` of its own (skills are only named there, they are installed on the runner). It counts for every run of the bot, work and review; empty, the layer is left out. Org admins change it; the bot cannot, it may suggest a change in an item or a comment.
3. **Working rules** for the whole organization, two of them: **Work** (implement and check against the ticket, the proof, findings and conflicts, new tickets, answers, leading an epic, what repeats) and **Review** (requirements, lenses, severity, the answer), under **Settings → Agents**: prefilled with the standard of werkbuch in the language of the organization, **Restore the standard** per kind. They say how to work; what werkbuch needs stands in the contract. Org admins change them.
4. **Guidance for agents** of the item's type, in the type dialog.
5. **Project information and rules for agents**, under **Project settings → Agents**.
6. **Cause and situation**, the job of the run: a line why the agent woke (assigned, CI red, review findings, conflict, a comment, an answer), the facts of the ticket (key, state, pull request and its CI, new comments of people since its last session), the states it may set with their steps, and the one call of `werkbuch-run` that reads the ticket, word for word. Then the branch, the findings, the question or the answers to its questions as quoted data and the title of the ticket. The text of the ticket is not in the prompt: the agent reads it and what else it needs itself.

The CLI also reads the rules of the code in the repo (`CLAUDE.md`, `AGENTS.md`). Commands and conventions belong there, the texts in werkbuch say how to work.

## Models

Not every run needs the strongest model. werkbuch picks the model when it queues a run; the first that fits wins:

1. **A model label of the item:** a label with **Model for agents** (in the label dialog). With several, the first in the order of the catalog; a child without one takes the epic's.
2. **The project**, a model per kind of run (**Project settings → Agents**).
3. **The bot**, a model per kind of run, then its default model.

The models come from a fixed list per CLI: Claude Code `haiku`, `sonnet` (default), `opus`, `fable`; Codex `gpt-5-codex` (default), `gpt-5-codex-mini`. A model of another CLI is skipped. The run shows the model and where it came from.

### Effort

For agents with Claude Code you also choose how much it thinks, the **effort** (`claude --effort`): `low`, `medium`, `high`, `xhigh` or `max`. It follows the same order as the model: a label with **Effort for agents**, then the project per kind of run, then the bot per kind of run and its **default effort**. Where none is set, werkbuch sends none and Claude Code takes its own default. Codex has no effort in werkbuch. The run shows the effort and where it came from.

## Places and order

A runner takes as many runs as its places allow (**Settings → Runners**: 2 in all, 1 per repo, 2 light). Light runs (reviews, questions at items without a strand, planning at an epic) count only in their own pot. Reviews and work at a pull request (CI, findings, conflicts) go first, then by priority of the item, then by age. A strand stays on its runner; a run of it waits while the runner is busy, and moves to another runner of the pool after 30 minutes offline. The children of an epic run at the same time, as far as they do not wait for each other and the places per repo reach.

## At the item

Every run is a line of the item's activity (filter **Runs**): its kind, the model and where it came from, the runner, how long it took, and why it waits. **Log** unfolds what the runner read from the CLI and grows while the run runs. Under the title a chip says that the agent is at work, and a notice says what needs a person: a brake, a run that failed or was canceled (**Start again**), a run that waits for its offline runner or for a runner with its CLI, an unauthorized merge, a bot that does not work as an agent in this project. Whoever may edit the item cancels a run, starts it again or gives the item back to the agent; after **Disconnect GitHub**, **Resume** goes on once the project has its repo again.

The section **Pull requests** lists the linked pull requests with their state, the checks of the head commit and the verdict of the review. A comment of the agent from a run (a review, an answer, a summary, or a comment it wrote itself during the run) links to it with **From a run**. The log is no live region for screen readers: a status says how many new lines came, at most every five seconds.

## MCP servers

Agents reach the repo and werkbuch. For data from elsewhere, for example the admin MCP of an app or an analytics tool, org admins keep MCP servers once under **Settings → MCP servers** and switch them on per project.

![The MCP servers of the organization: a local one started with npx and an HTTP one with a header](/screenshots/en/mcp-servers.png)

- **Kinds:** an **HTTP** server has an address (`https`, or `http` for a server in your VPN) and up to ten headers; a **local** server has a command, its arguments (one per line, no shell) and up to ten environment variables. The kind is fixed once created. The address may not be your own instance: the agent would get past its run token.
- **Short name:** the agent calls the tools as `mcp__<short name>__<tool>`; `werkbuch` and `werkbuch-…` are taken.
- **Values:** werkbuch keeps addresses, headers, arguments and variables encrypted. After saving it shows only the names of headers and variables; leave a value empty to keep it. If scheme, host or port of the address change, or the command or arguments, enter every value again (`422` otherwise). Everywhere else (lists, events, MCP) only the host or the command shows.
- **Per project:** **Project settings → Agents → MCP servers**, one switch per active server, off by default. Only org admins switch; admins of the project see the servers and who switches them. Whoever may assign the agent in the project reaches the data of these servers through it. A server switched off or made inactive is gone from the next run on.
- **In the run:** every run of the project (work, review, light work) gets the servers next to `werkbuch-run` and may call all their tools, also tools that write. A server that does not start or answer holds up no run. The [runner](/en/runner#equipment-of-the-machine) says how it passes them to Claude Code and Codex.

What you have to know:

- **The agent can read the key.** A key in a header, a variable or the address goes with the run to the machine, and an agent with a shell can read it there; it does not expire with the run. Create a key of its own for agents that may only read and that you can revoke alone.
- **The log shows excerpts.** The log of a run shows an excerpt of the arguments of every tool call and its error texts, also for these servers. The runner blanks header values, variable values and an address with a query, but not what a tool sends back.
- **Keys go in a header or a variable**, never in the address or the arguments: the address lands on the command line of Codex, and arguments show in the process list of the machine.
- **A local server runs on the runner's machine** with the rights of its user. Enter packages with a fixed version (`package@1.2.3`), or every run gets whatever is new.

## Variables

Some apps need values that are not in the repo before the agent can try them, for example the test keys of a payment provider. Admins of the project keep them under **Project settings → Agents → Worktree → Variables**: add a variable, replace its value or remove it, then save the form.

![The worktree of a project: the setup command and two variables whose values are stored](/screenshots/en/project-variables.png)

- **Name:** letters, digits and `_`, not starting with a digit, at most 64 characters, once per project. `WERKBUCH_…` and `GIT_…` (in any case) belong to the runner.
- **Value:** 1 to 8000 characters, also several lines. After saving werkbuch shows only the name and that a value is stored; leave the value empty to keep it. A new name needs a value.
- **At most 30** per project.
- **Who:** every member of the project sees the names, its admins change them. werkbuch keeps the values encrypted and never shows them again, not over REST or MCP, not in events.
- **In the run:** the setup and stop commands get them in their environment, in every run that changes code, next to `WERKBUCH_WORKTREE` and `WERKBUCH_STRAND`. So do the shell commands of an agent with Claude Code, from runner 0.8.0 on: it can check a key with a small `curl` without seeing it. The CLI itself does not, so a variable named `ANTHROPIC_API_KEY` changes neither its login nor its billing; neither do its MCP servers, the teardown command or a run without a place to write (a review, an answer to a comment). An agent with Codex gets them only through what the setup command writes. A changed value counts from the next run on, also in a worktree that exists, because the setup runs again. The prompt names the variables, never their values, and tells the agent never to print a value and to keep them out of commits, comments, pull requests and the proof. The [runner](/en/runner#variables) says how a setup command writes them into a `.env`.

What you have to know:

- **The agent can use the values.** Its shell sees them, and it reads what the setup command writes into the worktree. Use test keys or keys that may only read, never a live key with full rights.
- **The log hides the values.** The runner blanks the values in the output of the setup and stop commands and of the agent's shell commands; a value under eight characters stays visible.

## Skills

A skill is a procedure with a name: when an agent needs it and how it goes, for example how to write release notes. Org admins keep skills once under **Settings → Skills** and switch them on per project. Every run of the project names its skills with their description; the agent reads the text over `werkbuch-run` when the description fits what it is about to do. The contract and the working rules go first.

![The skills of the organization: a proposed new one, an active one with an open proposal and one switched off](/screenshots/en/skills.png)

- **Fields:** the **name** (lowercase letters, digits and `-`, unique, fixed once created) is how the prompt names it. The **description** (at most 1,000 characters) says when an agent needs it and stands in every run; the **text** (Markdown, at most 20,000 characters) the agent reads when it needs it. **Active** counts from the next run.
- **Versions:** every saved description or text is a new version with its number, author and time; the newest counts. **Versions** at a skill reads an old one and restores it, as a new version.
- **Per project:** **Project settings → Agents → Skills**, one switch per active skill, off by default. Org admins and the admins of the project switch; they see name and description, not the text. The switch counts for every run of every agent in the project, work and review.

![The skills of a project below its MCP servers: release-notes switched on](/screenshots/en/project-skills.png)

### Proposals

An agent that found a procedure that works can propose it as a new skill, or a new version of a skill of its project, with a reason in one or two sentences. Before that it looks over `werkbuch-run` at every skill of the organization (`skills` `list`, name and description, also the ones its project has not switched on) and the open proposals (`skills` `proposals`, only name and skill), so it proposes nothing twice. Nothing changes for runs until an org admin approves it. A new proposal for the same skill replaces the open one. On **Settings → Skills** a proposed new skill stands on top as **Proposed**, a skill with an open proposal shows **Open proposal**. **View proposal** shows its text, the reason, the agent and the item it came from next to the version that counts now:

![An open proposal next to the valid version, with the agent, the item and the reason](/screenshots/en/skill-proposal.png)

- **Approve:** the proposal becomes the next version, its author stays the agent. A new skill is active and switched on in the project of the run it came from.
- **Take over with changes:** the form opens with the proposed description and text; saving approves it with your changes.
- **Reject:** with a reason, which goes as a comment to the item the proposal came from, so the agent reads it in its next run.

With a [manager](/en/bots#the-manager) you do not have to check a proposal yourself. Its next round gets the text and holds it against the existing skills, the working rules, the `CLAUDE.md` of the target projects and the reason. Then it opens a ticket and asks an org admin there, with its recommendation, its findings and the projects it suggests. The options of the question approve the proposal as proposed or in the manager's version and switch it on in the projects named there, or reject it. A rejection takes your note as the reason, else the manager's. The card shows at each approve option the projects it switches on and the text of the manager's version. werkbuch does that with your rights; the manager itself decides nothing, and no other agent may ask such a question. If you decide the proposal under **Settings → Skills** first, or delete its skill, the question is withdrawn.

## REST and MCP

The runs are readable under `GET /api/v1/runs` (filters `work_item_id`, `runner_id`, `bot_id`, `project_id`, `status`, `type`), with `GET /api/v1/runs/{run}/events` for the log, `POST …/cancel` and `POST …/retry`. `GET /api/v1/work-items/{item}?include=links,agent` reads the pull requests and the state of the agent at an item. Over [MCP](/en/mcp) the tools `agents` and `manage-agents` do the same. The MCP servers of the organization read `GET /api/v1/mcp-servers` and `GET /api/v1/projects/{project}/mcp-servers`, over MCP `agents` with `list-mcp-servers` and `list-project-mcp-servers`, never with address, arguments or values. Org admins also create, change and delete them with a personal token (`POST`, `PUT`, `DELETE /api/v1/mcp-servers`) and switch them on in a project (`PUT /api/v1/projects/{project}/mcp-servers`), over MCP `manage-agents` with `create-mcp-server`, `update-mcp-server`, `delete-mcp-server` and `set-project-mcp-servers`. The values of headers and variables then run through whatever sends them: the script, or the context of the agent that calls the tool, and its logs. Give such a server its own key that may only read, never one of your own. The token of a run never reaches the MCP servers (403 `agent_forbidden`), so no agent gives itself a server. The variables of a project for the setup and stop commands read `GET /api/v1/projects/{project}/variables` (whoever sees the project, only the names) and set its admins with `PUT` as a whole, also with a personal token; a value left empty keeps the stored one. Over MCP that is `list-project-variables` and `set-project-variables`; the token of a run reads and writes neither. The skills, their versions and proposals go through `/api/v1/skills`, `/api/v1/skill-proposals` and `/api/v1/projects/{project}/skills`, over MCP the tools [`skills` and `manage-skills`](/en/mcp#skills); the token of a run lists every skill (`GET /api/v1/skills`, without text) and the proposals (`GET /api/v1/skill-proposals`, only `id`, `skill_id`, `name`, `status` and the times), reads the text of the skills of its project and proposes. Pairing a runner and connecting GitHub work only in the interface (the session).
