# GitHub

[Agents](/en/concepts/agents) reach their repos through GitHub apps, one private app per GitHub account: your own account, an organization, or several of them. The app pushes and opens pull requests for the agents, never a person; werkbuch writes reviews and comments with it, reads the checks and merges once CI is green and the review has no findings. GitHub tells werkbuch about pushes, pull requests and checks through the webhook of the app.

Every instance creates its own apps: werkbuch is self-hosted, so there is no shared app. GitHub.com only; GitHub Enterprise Server, GitLab, Gitea, Forgejo and Bitbucket are not supported.

## Before you connect

- `APP_URL` has to be reachable from the internet over HTTPS for `POST /github/webhook`: GitHub delivers its webhooks there (see [the webhook behind the proxy](#the-webhook-behind-the-proxy)). Everything else of the flow runs in your browser.
- You are an owner of the GitHub organization the app shall belong to, or it belongs to your own account and you are signed in to GitHub with it.
- Back up `storage/app/.app-key` (see [Backup](/en/backup)): it encrypts the private keys and the webhook secrets of the apps.

## One app per account

A private GitHub app can only be installed on the account it belongs to. So werkbuch keeps one app per GitHub account: repos of your own account need the app of your account, repos of an organization the app of that organization. Each app has its own installations, tokens, webhook secret and bot account (`<slug>[bot]`); a repo uses the app whose installation reaches it. An account has at most one app in an instance.

## Connect

1. **Settings → GitHub → Connect to GitHub** (org admins), or **Add another app** once the first one is there. Choose **My GitHub account** or **A GitHub organization** and enter its login. werkbuch proposes the login followed by ` werkbuch` as the name (names are unique on GitHub; you can change it there). An account that has its app already is refused.
2. GitHub shows the app with its permissions, webhook address and the way back filled in. Create it. GitHub returns to werkbuch, which keeps the app (ID, private key and webhook secret, encrypted).
3. GitHub asks where to install the app: choose the repos the agents shall work on. It returns to werkbuch again.

The page then shows every app with its installations and its shared repos, each with its project and whether a ruleset protects its base branch. **Change repos on GitHub** of an app adds or removes its repos at GitHub; werkbuch hears it through the webhook, and **Read again** fetches the lists of all apps by hand.

## Permissions

| Permission | Access | For |
|---|---|---|
| Contents | write | clone, push the branches of the agents, merge, delete merged branches |
| Pull requests | write | open pull requests, write reviews and comments, mark a draft ready |
| Checks | read | the check runs of a commit |
| Actions | write | workflow runs and the log of failed checks; starting failed CI jobs again (only once the installation has it, see [CI through werkbuch](#ci-through-werkbuch)) |
| Commit statuses | read | statuses that CI sets without check runs |
| Metadata | read | always required by GitHub |
| Workflows | write | let agents change files under `.github/workflows/` and merge such pull requests (only once the installation has it) |
| Environments | read | the names of the secrets and variables of an environment, see [CI through werkbuch](#ci-through-werkbuch) (only once the installation has it) |

The app listens to `pull_request`, `push`, `check_suite` and `check_run`, and GitHub always sends it the events of its installations. When a new version of werkbuch needs a permission an existing app lacks, add it yourself: at GitHub under **Developer settings → GitHub Apps → \<app\> → Permissions & events**, then accept the new permission on every installation of the app (GitHub asks the owner of each one). Until both are done, GitHub refuses werkbuch every token that asks for the missing permission: reading the CI and merging fail.

## Tokens per run

werkbuch never hands out the private key. Each run gets an installation token for the one repo of its project, valid for an hour and renewed by the runner while the run lasts:

| Run | Contents | Pull requests | Checks, Actions | Workflows |
|---|---|---|---|---|
| work with a place to write | write | write | read | write, if the installation has it |
| review, light work | read | read | – | – |

Reviews and light work (a question at an item without a strand, planning at an epic) get no token in the run at all: the runner clones with it and hands the agent the diff and the failed checks as files. Merges, reviews, comments at pull requests and reading checks werkbuch does itself, with tokens of its own.

When the project lets runs read [other repos](#a-repo-for-a-project), every run gets a second token for those repos alone, with **Contents** and **Metadata** *read*. The runner clones them with it into a folder of their own before the run and names them in the prompt; the agent never sees that token. A push from there goes out with the token of the project's own repo, and GitHub refuses it.

werkbuch asks for **Workflows** only when the installation has it: werkbuch reads the permissions of each installation from GitHub whenever GitHub tells of a change (and on **Read again**). An app without it works as before; only a push or merge that changes `.github/workflows/` is refused by GitHub.

## CI through werkbuch

The CI of the repo of a project can be read and started again through werkbuch, over REST and MCP, without a GitHub token of your own: werkbuch asks GitHub with the app. A job is named by its ID at GitHub, the same as of its check run.

- **Log of a job** (`GET /api/v1/projects/{project}/ci/jobs/{job}/log`, MCP `agents` `ci-job-log`): the job with its failed steps and the end of its log, at most 16 000 bytes from the start of a line, never the whole log. A failed step of the setup (checkout, a runner that went away, a timeout before the tests) points at GitHub, a failed test at the code.
- **History of a job** (`…/ci/jobs/{job}/history`, MCP `agents` `ci-job-history`): the job of the same name in the newest 10 runs of its workflow at its branch, every attempt a row with commit and conclusion, newest first. Red and green at the same commit is a flaky test; red at every commit since one is a failure that commit brought.
- **Start failed jobs again** (`POST /api/v1/projects/{project}/ci/runs/{workflowRun}/rerun-failed-jobs`, MCP `manage-projects` `rerun-failed-jobs`): a new attempt of a finished workflow run at GitHub, for who may change the items of the project and org admins, and the [round of the manager](/en/bots#the-manager). An agent may from a run that changes code, only for runs at the branch of its own strand; if the run has not finished, werkbuch answers `queued` and starts the jobs once the run finished ([red CI outside the pull request](/en/concepts/agents#the-flow)). Other runs get `403`. It needs **Actions** *Read and write* at the installation; without it the answer is `409 github_permission_missing`, and **Settings → GitHub** names at each installation the permissions it has not accepted yet.

- **Keys of an environment** (`GET /api/v1/projects/{project}/ci/environments/{environment}`, MCP `agents` `ci-environment`): the names of the secrets and variables of an environment such as `production`, so an agent can show which keys a release needs are still missing. werkbuch answers names only, never a value; it reads them with a token of its own, because the permission **Environments** also reads the values of variables, and no run gets that permission. It needs **Environments** *Read-only* at the installation; without it the answer is `503` with a sentence that names the permission. An environment GitHub does not know is `404`.

Reading needs only that you see the project.

## A repo for a project

Each project has at most one repo, and a repo belongs to one project at most. Project admins choose it under **Project settings → Agents**, among the repos the apps are installed on (grouped by app):

- **Base branch:** where pull requests go and what werkbuch merges into; empty is the default branch of the repo.
- **Other repos to read:** other repos of the same installation every run of the project may clone and read, a sister repo with a pattern to follow, say; it cannot push, open pull requests or write issues there. Another repo of the project starts without them.
- **Merge method:** squash (default: one commit per pull request), merge commit or rebase.
- **Merge only up-to-date PRs:** before the merge, werkbuch brings a newer base branch into the branch of the pull request and waits for the CI of that commit, one pull request of a repo and base branch at a time while the others wait in a merge queue (default on, see [the flow](/en/concepts/agents#the-flow)). Off, werkbuch merges on the CI of the head commit, even when the base branch moved on since. When the base changes files under `.github/workflows/`, this needs the permission **Workflows** (see above).
- **Merge Dependabot PRs:** werkbuch merges patch and minor updates of Dependabot on green CI, without an agent and without an item (default off, see [Dependabot](#dependabot)).
- **Ticket for red CI on the base branch:** red CI on the newest commit of the base branch becomes a bug ticket for the agent of the project (default off, see [Red CI on the base branch](#red-ci-on-the-base-branch)).
- **Comment at the PR:** with a new link, the app writes one comment at the pull request with links to the items and keeps it up to date (default on).
- **Review PRs of people:** see [pull requests of people](/en/concepts/agents#pull-requests-of-people).
- **Release tickets:** off, tags or branches, see [release tickets](#release-tickets).

Without a repo, agents work in a folder of their own and end with a summary as a comment.

## Rulesets

A ruleset on the base branch is optional, and private repos on GitHub's free plan have none. Where you can, set one: pull request required, the CI check green. werkbuch merges through the pull request and needs no bypass, as long as the ruleset requires no approval. The page of the instance shows per repo whether a ruleset protects the base branch, as a hint only.

### Approval required

The app opens the pull request of an agent and writes the verdict of its review itself, and GitHub lets nobody approve their own pull request. A ruleset that requires an approval (`required_approving_review_count` 1 or more) blocks the merge of werkbuch for good. Then put the app in the bypass list of the ruleset, for pull requests only:

- **On GitHub:** **Settings → Rules → Rulesets →** the ruleset of the base branch **→ Bypass list → Add bypass**, pick the app and choose **For pull requests only**.
- **With `gh`:** with the owner and name of the repo, the name of the ruleset (here `main`) and the ID of the app: `app_id` in `GET /api/v1/github` or over MCP `agents:get-github`, or on GitHub in the settings of the app under **App ID**:

```sh
id=$(gh api repos/OWNER/REPO/rulesets --jq '.[] | select(.name=="main" and .source_type=="Repository") | .id')
gh api repos/OWNER/REPO/rulesets/$id > ruleset.json
jq --argjson app APP_ID '{name, target, enforcement, conditions, rules, bypass_actors: ((.bypass_actors // []) + [{actor_id: $app, actor_type: "Integration", bypass_mode: "pull_request"}] | unique)}' ruleset.json \
  | gh api -X PUT repos/OWNER/REPO/rulesets/$id --input -
```

The bypass also covers **Require branches to be up to date before merging**. The price: through a pull request the app could merge past every rule of this ruleset, without an approval, with red CI or with a branch that is behind. Pushing to the base branch directly it cannot. werkbuch merges only after green CI and a review without findings; people still need the approval.

With or without a ruleset, werkbuch watches the base branch, see [unauthorized merge](#unauthorized-merge).

## Linking pull requests

A pull request in the repo of a project links to the items it names, in its title, its description (not in code) or its branch name. Only keys of that project count, former identifiers too, in any case:

| In the pull request | Effect |
|---|---|
| `fix`, `fixes`, `fixed`, `fixing`, `close`, `closes`, `closed`, `closing`, `resolve`, `resolves`, `resolved`, `resolving` before keys | links, and closes on merge |
| `ref`, `refs`, `references`, `part of`, `relates to`, `related to` before keys | links, never closes |
| a key without a word, in the text or in the branch name | links, never closes |
| `skip` or `ignore` before keys | takes the link back |

A word may take a colon, several keys go by comma or `and`: `Fixes: WEB-12, WEB-13 and WEB-14`. A key that disappears from title, description and branch keeps its link; only `skip` takes it back. Pull requests of agents carry `Fixes <KEY>` and are linked by their strand anyway.

What a link moves is set in the workflow: [steps of the agents](/en/concepts/workflows#steps-of-the-agents) and [pull requests](/en/concepts/workflows#pull-requests). In short: a draft moves nothing; an open pull request moves its items from Backlog or Unstarted to **In review**; merged into the base branch, it moves the items it closes to **Merged**, unless another pull request at the item is still open. The section **Pull requests** of the item shows each link with its state, the checks of the head commit and the verdict of the review.

## Dependabot

With **Project settings → Agents → Merge Dependabot PRs** on, werkbuch keeps every open pull request of Dependabot into the base branch without an item: a pull request werkbuch merges appears in no list. Only when werkbuch holds it (see below) does it become an item of the default type with the title of the pull request, made by the default bot and linked as a pull request that closes it. No agent works on it and no review agent reviews it.

werkbuch merges one Dependabot pull request of the repo at a time, the oldest first, once the CI of its head commit is green:

- Only patch and minor updates merge. Dependabot names the type of each update in its commit message (`update-type`); a major update, also in a grouped pull request, or a commit without a type (one someone else pushed) is never merged.
- Is the pull request behind the base branch (another one merged meanwhile), werkbuch first brings the base into its branch with a merge commit marked `[dependabot skip]`, so Dependabot may still rebase it, and waits for the CI of that commit. With **Merge only up-to-date PRs** on, the pull requests of the agents share this turn: while one of them gets the base or waits for it, the Dependabot pull request waits, and an agent's pull request waits behind a Dependabot pull request that got the base.
- The merge goes with the merge method of the project and counts as werkbuch's own: the [guard](#unauthorized-merge) stays quiet. While the guard holds the project, nothing merges. The [release ticket](#release-tickets) names the pull request in a comment of werkbuch; a pull request with an item goes to **Merged** and appears in the next release like any merged item.

A major update, red CI, a conflict or a merge GitHub refuses goes to the lead of the project, with a comment that names the reason; for a major update the comment also quotes what Dependabot's commits say: each package with its old and new version and the links to the release notes. With a [manager](/en/bots#the-manager), the pull request goes to the manager instead, if it is a member of the project and the workflow has the [step](/en/concepts/workflows#steps-of-the-agents) `ready` (without it, the assignment would start its work at the item): its round sees every held pull request with the reason, since when, the red jobs and who has it, creates a ticket for the developer bot when the update breaks code, waits for Dependabot to rebase a conflict and asks the lead about a refused merge. For a major update it asks the lead once with three options: **Switch** makes a ticket for the developer bot that brings in the new major version; **Ignore** makes a ticket for the developer bot that adds an `ignore` rule for this major version to `.github/dependabot.yml` and closes the pull request; **Later** leaves it until Dependabot proposes newer versions, and the manager asks again then. A rebase with the same versions keeps the pull request held without a new comment. Cancelled CI (a check cancelled, none red) is no reason: werkbuch waits as for running CI until someone starts the run again. Every reason holds only that head commit: when Dependabot rebases the pull request and its CI is green, werkbuch merges it after all, unless it still contains a major update. A pull request closed without a merge (Dependabot replaced it, or someone closed it) cancels its item if it has one, unless a person closed the item before. Off, werkbuch leaves pull requests of Dependabot alone, as without the setting.

## Red CI on the base branch

With **Project settings → Agents → Ticket for red CI on the base branch** on, werkbuch looks at the CI of the base branch each time a check suite of a commit there completes. When the commit is still the newest one of the branch and its CI ended red, werkbuch creates a ticket of the type Bug (of the default type when the project has no Bug or Bug requires a property werkbuch cannot fill) with high priority, made by the default bot. It names the branch, the commit, the pull request whose merge made the commit, and every failed check with a link. It tells the agent to check first whether the newest commit is still red, then to fix the cause instead of weakening a test.

- With exactly one agent switched on in the project the ticket is the agent's, in the state for **Ready**, and the agent starts at once. With several, the review agent of the project does not count; with none or still several the ticket goes to the lead of the project. While the [guard](#unauthorized-merge) holds the project, the ticket is made, but its run waits.
- While such a ticket is open, werkbuch makes no second one: a later red commit is added to the open ticket as a comment, once per commit.
- Is the red commit the merge of a pull request linked to an earlier such ticket (the fix did not make the branch green), the new ticket goes to the lead instead of the agent and names the earlier one.

What counts as red:

- Only checks a push to the base branch or a schedule started: workflow runs of GitHub Actions with the event `push` or `schedule` on that branch, and their jobs; of each workflow only its newest run. Runs of a tag or release, a start by hand and Dependabot's own runs do not count. Check runs of other apps always count, since werkbuch cannot tell what started them. Commit statuses do not count.
- Only the newest attempt of each check. While a check or workflow run that counts still runs or waits, nothing happens; the end of its suite looks again. A run that waits for the approval of an environment holds the judgement until it ends.
- Red are `failure`, `timed_out` and `startup_failure`. A cancelled run alone is not red.
- Is there a newer commit on the branch by then, only its CI counts.

A new security advisory for a package already in the lockfile turns the audit red without a push. So that it becomes a ticket before a pull request turns red on it, run the audit on the base branch on a schedule as well, for example once a day:

```yaml
on:
  push:
    branches: [main]
  schedule:
    - cron: '17 5 * * *'
```

GitHub runs scheduled workflows only on the default branch of the repo. While the ticket of a commit is open, a red audit on the following days adds nothing. Once it is closed, the same commit gets a new ticket only for a check that ended red after the close, such as the audit a week later; what was red already when it closed makes none.

Switching it on makes no ticket for older commits; it applies from the next CI result. werkbuch judges at the end of each check suite: if GitHub loses the delivery of the last suite that ends, no ticket is made for that commit, and the next push looks again. The CI of pull requests is handled as before.

## Release tickets

"Done" means merged, not released. With release tickets on, werkbuch keeps one open ticket per project that lists every item merged into the base branch but not released yet. Project admins switch it on under **Project settings → Agents → Release tickets**; it needs the repo of the project and is off by default.

The ticket is an item of the default type of the project with the label **Release**, called **Next release**, assigned to the lead of the project. It names its items with the relation **relates**; their status stays as it is. werkbuch takes an item into the ticket when a commit names its key (anywhere in the message, `skip` aside) or comes from a pull request linked to it; a squash-merged epic with its own branch brings its children. A commit without a key and without a linked pull request shows nowhere. Relations you add by hand stay; werkbuch removes only its own. A [Dependabot](#dependabot) pull request werkbuch merged without an item stands in one comment of werkbuch at the ticket, with its title and a link; werkbuch writes that comment anew when the list changes.

On a release, the open ticket keeps exactly what was released, is renamed (**Release v0.5.0** or **Release 2026-12-03**) and moves to the step **Merged** of the workflow, else to the first status of the category Completed. What is left goes into a new ticket right away. werkbuch assigns the lead only when it makes a ticket: an assignee you change or remove stays, and a new lead gets the next new ticket. A release without items and without Dependabot updates makes no ticket. Nobody gets a notification about it; the history shows the changes with the reason **Release**. A pull request linked to the open ticket (to prepare the version, say) does not close it when merged.

There are two modes:

- **Tags:** a tag that matches one of the patterns whole is a release. One to ten patterns, one per line, each with at least one placeholder: `{major}`, `{minor}`, `{patch}`, `{year}` (four digits), `{month}`, `{day}` and `{n}` (a running number); each stands for digits. The default is `v{major}.{minor}.{patch}` and `v{major}.{minor}.{patch}-rc.{n}`. Releases by date take `v{year}.{month}.{day}` and `v{year}.{month}.{day}.{n}`. The highest tag counts, compared from the first placeholder on: `v0.5.0-rc.1` comes before `v0.5.0`. Each release candidate is a release of its own, and `v0.5.0` holds only what came after the last one; without an `-rc` pattern they do not count. A tag lower than the last one (a backport) changes nothing. The same tag set again on another commit is the same release: its ticket is updated, no second one comes.
- **Branches:** what lies in the release branch is released, for example `main` while agents merge into `develop` (the base branch). The release branch is required and differs from the base branch. Merging the base branch into it closes the open ticket; a hotfix directly on the release branch closes only itself.

werkbuch compares the commits through GitHub after each push that counts (base branch, release branch, a matching tag, also deleting one) and after you save the setting. When switched on, it takes the current state without a ticket for the past; in tag mode without a matching tag, the head of the base branch counts as the start. Changing the mode, the patterns, the release branch or the base branch is never a release: the open ticket stays and is compared anew. The settings show when werkbuch last updated, the last release and a link to the open ticket. When GitHub does not answer, answers incompletely or no longer knows the last release, werkbuch changes nothing, shows the reason and tries again; switching off and on starts anew from the current state. Switching off or taking the repo away leaves the tickets as they are; another repo starts with release tickets off.

Known limits:

- **Branch mode needs real merges.** A squash or rebase from the base branch into the release branch makes new commits, and the old ones stay open.
- A cherry-pick is another commit: its item is in the release and stays listed as open until the base branch is released.
- A deleted tag that no new one follows does not take its release back.
- Several independent version lines in one repo (`app-v…` and `api-v…`) count as one.
- A revert names the key and counts the item too, as does a key a message mentions only in passing.
- GitHub sends no push event when more than three tags come at once; the next push catches up.

### Releasing from werkbuch

In the mode **Tags** a question at the release ticket can release. An option with the action `release` names its tag (`v0.5.0`, `v0.5.0-rc.1`), a one-line input with that action takes another one (**Other version**, only without a release PR: with **Release PR** the version is in the pull request, and werkbuch refuses a typed one), and each must match a pattern of the project, else werkbuch refuses the question or the answer. When a person who may set up the agents of the project picks it, werkbuch sets the tag on the head of the base branch through the app, and the open ticket closes as above. Members without that right see why they cannot pick it. When GitHub refuses the tag, werkbuch itself asks the lead of the project at the same ticket, with the error and the options **Try again** and **I will take it**.

**Before the tag** chooses what a release needs first: **Nothing**, or a **Release PR** for projects that put the version or upgrade notes into the code.

With **Release PR** the release PR is the pull request of the item that **blocks** the open release ticket. werkbuch does not merge it by itself, however green and approved it is; the approval merges it like any pull request of an agent and sets the tag on the merge. If tickets landed on the base branch since the head of that pull request, the approval does nothing: werkbuch says so at the release ticket, the agent updates the pull request, and the release is asked for again. While GitHub still computes the pull request or a CI runs, the approval waits as any merge of an agent does; a merge that fails, or still waits after the last attempt, becomes a question to the lead like a refused tag.

With a [manager](/en/bots#the-manager) the release comes to you on its own. Once the open release ticket has a ticket and no question is open at it, the manager proposes the version from the commits since the last release (`feat` a minor, a breaking change a major, before 1.0 a minor, anything else a patch). With **Release PR** it first gives an item "Release vX.Y.Z vorbereiten" to the developer bot and asks only once that pull request is green. It asks the lead at the release ticket with the version, a short summary of the changes, **Release vX.Y.Z**, **Erst RC** (only when a pattern knows an RC), **Später** and, without a release PR, **Andere Version**. With **Release PR** the version comes from the pull request; for another one (a major release, say) write it as a note to **Später** or as a comment at the release ticket, and the manager has the pull request changed and asks again. After **Später** (the option with the ID `later`) werkbuch refuses another release question at that ticket for 24 hours (`409 question_release_later`), unless a new ticket joins the release. When tickets join while the question is open, the manager withdraws it and asks anew. The manager itself never sets a tag and never merges.

A ruleset that protects tags (such as `release-tags` on `refs/tags/v*`) refuses the tag of the app until the app is in its bypass list. Add it as for the base branch, but with **Always** instead of **For pull requests only** (with `gh`: the name `release-tags` and `bypass_mode: "always"`). Whether the tag of the app starts a workflow on `push: tags` (a deploy) is still to be checked on a real repo: tokens of an installation start workflows, the `GITHUB_TOKEN` of a workflow does not.

## Unauthorized merge

werkbuch knows its own merges. When the app of the repo pushes to the base branch of a project and no merge of werkbuch explains it (a direct push, or a merge through the API with the token of a run), werkbuch

- pauses every strand of the project and cancels its running runs,
- comments at the items whose runs pushed, where it can tell,
- notifies the org admins, and shows a banner under **Project settings → Agents**.

A project admin checks the commit at GitHub, reverts it if needed and chooses **Confirm and continue**; the strands are woken again. A ruleset (pull request required, no bypass) keeps such pushes away before they happen.

## Disconnect

**Disconnect** at an app makes werkbuch forget that app: the projects with one of its repos lose it, their open strands pause, their running and waiting runs are canceled; the other apps and their projects stay as they are. Pull requests and branches stay on GitHub, and so does the app until you delete it there (**Settings → Developer settings → GitHub Apps** of the account or organization). To connect the account again you create a new app. Once a project has its repo again, **Resume** at an item wakes the agent of its strand again.

## The webhook behind the proxy

GitHub sends every event as `POST APP_URL/github/webhook`:

- It has to be reachable from the internet, also when the rest of werkbuch is only reachable through a VPN or behind a login of the proxy. Pass this one path without extra authentication. It is one address for all apps: werkbuch finds the app by `X-GitHub-Hook-Installation-Target-ID`, checks the signature (`X-Hub-Signature-256`) with the secret of that app and answers `401` to anything unsigned or of an app it does not know.
- Bodies reach up to 25 MB. nginx in the image takes 32 MB; allow at least as much at your proxy (`client_max_body_size 32m` for nginx).
- An address that sends 60 unsigned requests in a minute gets `429` before werkbuch reads the body. GitHub itself is never counted.
- werkbuch answers at once with `202` and works the delivery off in the queue; a delivery that GitHub sends again counts once.

GitHub keeps the recent deliveries of the app with their answers: **Settings → Developer settings → GitHub Apps → \<app\> → Advanced**. That is the first place to look when nothing arrives.

## Troubleshooting

- **“The GitHub account has its app already” after creating an app:** you were signed in to GitHub as an account that has its app in werkbuch (or another than you named). GitHub created the app anyway; werkbuch names its slug. Delete it at GitHub under **Settings → Developer settings → GitHub Apps**, sign in with the right account and connect again.
- **“GitHub did not answer while creating the app”:** coming back from GitHub, werkbuch turns the code GitHub sends into the app and waits up to 30 seconds for it; GitHub ends a request itself after 10 seconds. The message comes when GitHub sent no answer or a server error, mostly while GitHub has trouble (see [githubstatus.com](https://www.githubstatus.com)). The code holds only once: connect GitHub again in a moment. If GitHub created the app all the same, the message names it (`<login> werkbuch`, or the name you gave it at GitHub) and links the list of the apps of the account, also as a notice on the GitHub page; delete it there first (if you were signed in to GitHub as another account, the app is under that account). If GitHub created the app but answered incompletely, the message says so: delete it at GitHub and connect again.
- **Read again names an account:** GitHub did not answer for the app of that account; the other apps were read. Check the app at GitHub (suspended, deleted) and read again.
- **A repo is missing in the list:** add it under **Change repos on GitHub**, then **Read again**.
- **Pull requests do not link:** the key belongs to another project, stands only in code, or the delivery did not arrive (see the recent deliveries).
- **CI is not seen:** werkbuch reads check runs, workflow runs of GitHub Actions and commit statuses of the head commit. CI that sets none of the three stays invisible, and a missing permission (see [permissions](#permissions)) hides what it covers.
- **The merge fails:** a ruleset asks for an approval and the app is not in its bypass list ([approval required](#approval-required)), or the base branch moved and the pull request has a conflict (werkbuch then starts a conflict run).
