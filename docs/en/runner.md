# Runner

A runner is a machine of yours on which [agents](/en/concepts/agents) work: a Mac or a Linux computer with Claude Code or Codex. The daemon `werkbuch-runner` fetches runs from your instance over HTTPS, starts the CLI headless in a folder of its own per item and reports the log and the result back. It needs no open port and no Expose: it only ever calls werkbuch.

Everything that is set up per instance (names, places, which bot works where, rules, models) lives in werkbuch. The machine only keeps the address of the instance, its token and what belongs to the machine: the login of the CLI, the MCP servers, skills and plugins of its user, and what the projects need to build and test.

## What you need

- macOS (Apple Silicon or Intel) or Linux, `arm64` or `amd64`. Windows is not supported.
- `git`, and Claude Code (`claude`) or Codex (`codex`) installed and signed in for the user the runner runs as.
- For runs that change code: what the projects need to build and test, for werkbuch itself Colima, DDEV and Node. The setup command of a project starts it per worktree (see [setup and teardown](#setup-and-teardown)).
- Outgoing HTTPS to your instance and, for projects with a repo, to `github.com`.

## A user of its own

An agent works unattended with all the rights of the user the runner runs as: it reads, writes and runs commands. The machine is the boundary. Give the runner a user of its own:

- **No admin rights**, no access to private data: no personal mail, password manager or SSH keys.
- **Nothing personal in its harness:** whatever is set up for that user (MCP servers, skills, plugins, hooks, a `~/.claude/CLAUDE.md`) runs in every run. Time tracking hooks or a personal token of werkbuch do not belong there.
- **macOS:** create a standard user under **System Settings → Users & Groups**, sign in as that user once and set it to sign in automatically after a restart (**Users & Groups → Automatically log in as**; FileVault has to be off for that). A launch agent only runs while its user is signed in. Keep the Mac awake: **System Settings → Energy** (or **Battery → Options**), "Prevent automatic sleeping when the display is off", or `sudo pmset -a sleep 0` from an admin account.
- **Linux:** a user unit of systemd stops when its user signs out. `sudo loginctl enable-linger <user>` keeps it running without a session.

Sign in the CLI as that user before you install the runner: start `claude` once and follow its login, or run `codex login`.

## Install

Org admins find the command under **Settings → Runners → Connect a runner**. It holds a one-time code (ten minutes, once):

```sh
curl -fsSL https://pm.example.com/runner/install.sh | sh -s -- --code ABCD-EFGH
```

Run it in a terminal of the runner's user, never as root and never with `sudo`. The script

1. downloads the runner of this instance for the system and architecture of the machine (`/runner/download/<os>/<arch>`), checks its SHA-256 sum and puts it into `~/.local/bin/werkbuch-runner`,
2. pairs it with the code (`werkbuch-runner login`); the runner sends its name, system, architecture and version and gets a token of its own, which it keeps in the keychain,
3. sets it up as a service of the user and starts it.

The dialog in werkbuch says as soon as the runner has connected. Options of the script: `--name <name>` names the runner (default: the host name; you can rename it in werkbuch later), `--prefix <dir>` installs elsewhere than `~/.local`, `--no-service` writes the service without loading it. An expired or used code ends with a message in the terminal; make a new one in the dialog.

Running the script again with a new code replaces the service on the machine, without a second one, but werkbuch sees a **new** runner: a new card with a new token, the default places and perhaps another name. The old card stays and is not revoked, runner pools that name the old runner do not take the new one, and strands of the old one move only after 30 minutes offline. Afterwards revoke the old card, set the places of the new one and tick it in the runner pools of the bots that used the old one.

| Where | What |
|---|---|
| `~/.local/bin/werkbuch-runner` | the binary |
| `~/.config/werkbuch-runner/config.yaml` | the address of the instance |
| keychain, service `werkbuch-runner` | the runner token (on Linux without a Secret Service: `credentials.json` next to the config, readable by the user alone) |
| `~/.local/state/werkbuch-runner` | state, the socket of the TUI, the log of the launch agent (`runner.log`) |
| `~/.local/share/werkbuch-runner` | the clones of the repos, the worktrees of the runs and, under `checkouts/`, the code the rounds of the manager read |

## The service

| | macOS | Linux |
|---|---|---|
| File | `~/Library/LaunchAgents/dev.werkbuch.runner.plist` | `~/.config/systemd/user/werkbuch-runner.service` |
| Restart | `launchctl kickstart -k gui/$(id -u)/dev.werkbuch.runner` | `systemctl --user restart werkbuch-runner` |
| Log | `~/.local/state/werkbuch-runner/runner.log` (cut at 10 MB, one older file `runner.log.1`) | `journalctl --user -u werkbuch-runner` |

The service starts with the user's session and again after a crash. `werkbuch-runner service uninstall` stops and removes it, `werkbuch-runner service install` sets it up again.

## Commands

```sh
werkbuch-runner           # the TUI (in a terminal)
werkbuch-runner status    # what the daemon does now
werkbuch-runner doctor    # check CLIs, keychain, instance, token, git and equipment
werkbuch-runner update    # update to the version the instance expects
werkbuch-runner logout    # forget the instance and its token
werkbuch-runner version
werkbuch-runner login https://pm.example.com --code ABCD-EFGH   # pair by hand
werkbuch-runner daemon    # what the service runs
```

## TUI

`werkbuch-runner` without a command opens the TUI. It reads the daemon every two seconds and changes nothing but the login: everything else is set in werkbuch.

- **Status** (`1`): instance, version, connection, the places werkbuch sets, CPU, GPU, memory and disk with the last five minutes, the running runs with branch, session and worktree, the recent ones.
- **Runs** (`2`): the runs and the log of the chosen one, live while the agent works. `enter` shows the log in full, `f` follows it, `c` cancels the run after a question.
- **Doctor** (`3`): the checks of `werkbuch-runner doctor`, made by the daemon with its own environment.

`tab` or `1` to `3` switch tabs, `?` shows the keys, `l` logs out (in the tab **Status** only), `q` quits.

## Doctor

`werkbuch-runner doctor` and the tab **Doctor** check:

| Check | OK when |
|---|---|
| config | the address of the instance is set |
| keychain | the runner token is there |
| instance | werkbuch answers |
| token | werkbuch takes the token (refused: the runner was revoked, pair it again) |
| git | `git` is installed |
| agents | at least one CLI is installed and signed in, with its version |
| data | the data folder is writable, with the free space |
| checkouts | the checkouts of the rounds of the manager, each with its commit and last fetch (none before the first round) |
| sandbox | a round of the manager can start with each installed CLI (macOS, Claude Code 2.1.332 or Codex 0.179.0 or newer) and the Claude Code settings of the runner's user have no sandbox settings (else a warning) |
| round tools | the shell of a round finds `git` and `rg`, and neither is a script in the home or temporary folder (else a warning) |
| equipment | the MCP servers, skills and plugins of the CLIs |
| werkbuch access | no MCP server of the machine reaches this instance (a warning) |
| daemon | the daemon runs and reaches werkbuch |

Run it in the environment of the service: the TUI asks the daemon, so it sees the `PATH` and keychain of the launch agent, which can differ from your shell.

## Settings in werkbuch

Each runner is a card under **Settings → Runners**: online (a contact within the last minute), version, system, load, the usage of the Claude subscription, the CLIs with version and login, the equipment, and the runs on it with **Cancel**. There you rename it, revoke it (its token stops working, its running runs are canceled, waiting ones go to the other runners) and set its **Places**:

| Places | Default | Counts |
|---|---|---|
| in all | 2 | runs that change code (work with a place to write) at once |
| per repo | 1 | of those per repo (two runs of one repo share the test database of DDEV) |
| light | 2 | reviews and light work, in a pot of their own |

The runner gets the places with every answer; a change holds without a restart. Which runner a bot uses is its **runner pool** (**Settings → Bots → Set up agent**; none ticked: every runner).

### Limit of the Claude subscription

The runner reads how much of the Claude subscription its user has used, as `/usage` of Claude Code shows it: the session (five hours) and the week, each with when it resets. It asks every five minutes with the sign-in of Claude Code (on macOS from the keychain, else `~/.claude/.credentials.json`) and sends only the percents to werkbuch; the card shows them as bars.

Under **Places** you set a **limit** in percent: once the session or the week reaches it, the runner takes no new runs of Claude Code; running ones run to their end, runs of Codex still go. A run that waits for it says so at the item (*the runner reached its limit of the Claude subscription*) and starts once the usage is below the limit again, the limit goes up or another runner of the pool below its limit takes it. Without a limit, or while nothing is known (no sign-in, a runner of an older version), nothing is held back.

### Setup and teardown

The setup and teardown commands of the worktrees belong to the project (**Project settings → Agents**): the runner runs the setup with `sh -c` in the worktree before every run that changes code, and the teardown before it removes the worktree. Both see two variables: `WERKBUCH_WORKTREE`, the absolute path of the worktree, and `WERKBUCH_STRAND`, the name of the strand as a project name (lower case letters, digits and `-`).

The **stop command** (optional) runs in the worktree after every run that changes code, also after a failed, canceled or timed-out one, with the same variables; a light run (a review, a question at an item without a strand, planning at an epic) never runs it. Use it to stop the app of an idle strand without deleting data, with DDEV `ddev stop`; the next setup starts it again. Its output is in the log of the run. When a strand ends (merged or closed), the runner removes its worktree, teardown first, at its next contact with werkbuch; the sweep after three days of no use stays as a fallback.

Without a setup command the agent gets a bare checkout: no dependencies, no database, nothing to run the tests with. The setup runs before every run that changes code, also in a worktree that already exists, so write it so it can run again and again on the same worktree; its output is in the log of the run, and a failed setup ends the run. Light runs (reviews, questions at items without a strand, planning at an epic) run without a shell and get no setup (so a heavy setup does not slow them down); the teardown still runs when the worktree of their strand goes (each command may take up to 15 minutes). A review therefore reads the pull request without installed dependencies (`vendor/`, `node_modules`) and runs no tests or tools. That is on purpose: installing would run the package scripts of the pull request, and a review runs nothing of it. It relies on the green checks it starts on, and a finding that rests on the code of a package it writes as a question; the author answers it at the ticket with the quote from the package.

With DDEV, each worktree needs a project name of its own, set in the git-ignored `.ddev/config.local.yaml` (never with `ddev config --project-name`, which changes the tracked `.ddev/config.yaml`). The setup command for werkbuch itself (the app sends its live updates to Reverb in its own container, `REVERB_HOST=127.0.0.1` from `.env.example`, so the host of the worktree only matters to the browser):

```sh
set -e
cd "$WERKBUCH_WORKTREE"
n="wb-$WERKBUCH_STRAND"
printf 'name: %s\n' "$n" > .ddev/config.local.yaml
[ -f .env ] || cp .env.example .env
ddev start -y
ddev composer install --no-interaction
ddev exec pnpm install --frozen-lockfile
grep -q '^APP_KEY=base64' .env || ddev artisan key:generate
ddev artisan migrate --force
ddev artisan app:search-sync
```

For another Laravel app the same without `app:search-sync`, a command of werkbuch. The teardown command removes the DDEV project with its database:

```sh
cd "$WERKBUCH_WORKTREE" && ddev delete -Oy
```

### Variables

The setup and stop commands also see the [variables of the project](/en/concepts/agents#variables), from runner 0.7.0 on (an older runner leaves them out and updates itself to the version of the instance). From runner 0.8.0 on the shell commands of an agent with Claude Code see them too: the runner writes them into a file of its private folder (`0600`), which Claude Code reads before every shell command (`CLAUDE_ENV_FILE`), and removes it with the run; the CLI itself never gets them in its environment. Otherwise the runner keeps them only in memory; whether they land in the worktree is up to the setup command. This one writes two of them into the `.env` of the app, a line each, and leaves the rest of the file as it is:

```sh
set -e
cd "$WERKBUCH_WORKTREE"
[ -f .env ] || cp .env.example .env
for name in STRIPE_SECRET_KEY STRIPE_WEBHOOK_SECRET; do
  value=$(printenv "$name") || continue   # not kept in the project: the line stays as it is
  grep -v "^$name=" .env > .env.next || true
  printf '%s="%s"\n' "$name" "$value" >> .env.next
  mv .env.next .env
done
```

It suits values without line breaks and double quotes. The setup runs again before every run that changes code, so a changed value reaches the `.env` with the next run; restart what has read the old one (with DDEV `ddev restart`).

## A run on the machine

1. Without work the runner asks every 3 seconds, after a minute without work every 10 seconds. It sends its load, CLIs, equipment and the usage of the Claude subscription and gets its places and the version werkbuch expects.
2. A run comes with everything it needs: the item, the prompt built by werkbuch, the model, a token for werkbuch and, for a project with a repo, a token for the repo.
3. Per repo the runner keeps a bare clone; per item (a **strand**) a worktree on the branch `agent/<KEY>-<slug>`. A project without a repo works in a folder of the strand.
4. It starts the CLI there with a private folder of the run (MCP config, prompt, tokens), sends a heartbeat every 15 seconds and the log at most once a second, and at the end the result: status, session, commit, summary (2 000 characters for lists) and the full answer, or the verdict, and the tokens the CLI spent. The run at the item shows them: input (prompt cache included, with the share read from and written into the cache) and output. Codex counts the whole session; for a continued session werkbuch takes out what the earlier runs of the strand already counted. The comment of the bot at the item (blocked, no change, a project without a repo) is the full answer.
5. Work at an open strand continues its session; a review always starts afresh.
6. Comments of people that werkbuch hands to a running run that changes code come with the heartbeat. Claude Code gets them as further messages of its session (it runs with `--input-format stream-json` and stays until every message has its answer); the runner confirms them with the next heartbeat. Codex cannot take messages while it runs: werkbuch wakes the agent with them after the run.

Time limits, fixed: **120 minutes** for work, **30** for light work, **20** for a review. At the limit the runner stops the CLI (SIGTERM, after 10 seconds SIGKILL, with everything it started) and reports `timed_out`. The job tells the agent its limit in minutes and the time it ends (UTC), so it can save its work in time. A run without a heartbeat for a minute counts as lost and is queued again once; the second time it fails. When the CLI ends with an error, the runner tells werkbuch whether it may pass by itself (`transient`: a 429, a 5xx or 529 overloaded the CLI gave up on, no connection, the usage limit, with its reset time when the CLI names it) or not (`permanent`: an unknown model, a CLI not signed in, any other error); werkbuch runs a transient one again up to three times in the same worktree and session ([When a run fails](/en/concepts/agents#when-a-run-fails)). Codex waits for a lost connection by itself until the time limit. When the runner of a strand is offline for more than 30 minutes, another runner of the pool takes the strand over with a fresh session on the same branch. A worktree of a strand that ended goes after three days, with the teardown command.

Commits carry the name of the bot and `<handle>@users.noreply.<host of the instance>`.

## What a run may do

| | Work with a place to write | Review, light work |
|---|---|---|
| Files | everything the user may | read the worktree and the private folder of the run only |
| Commands | everything (Claude Code with `--permission-mode bypassPermissions`, Codex without sandbox) | none (Claude Code only `Read`, `Grep`, `Glob`, without the settings of the repo; Codex `--sandbox read-only`) |
| Git | clone, commit, push with a token of the repo (`contents: write`, `pull_requests: write`, `workflows: write` if the installation has it); `gh` with the same token | no token, no `gh`; the runner prepares the diff and the failed checks as files |
| werkbuch | token of the bot with `read`, `write`, `mcp` | token of the bot with `read`, `mcp` for a review, with `read`, `write`, `mcp` for light work |

The token for werkbuch is a token of the bot for this one run: it expires with the time limit and is revoked at the end. The rights of the bot in the project hold as for any token. A run of the kind work may with it read, create items (also with a start state and an assignee), write the description and values of an item, set its status, assign it (people, bots, nobody), set its parent, add and remove relations, comment (also in the same call as a change it may make), react, attach and write wiki pages. It sets only the statuses its workflow allows agents: those of the agent steps, the start state and the ones ticked under **Agents may set this status** (`409 agent_state_not_allowed`, the sentence names the allowed ones). It never closes an item while a pull request of an agent is open there, a draft too (`409 agent_open_pull_request`): done comes from the merge. It sets an epic to the review step or to a completed status only without open children (`409 agent_open_children`, the sentence names their keys). A ticket that waits for a person because werkbuch or a person stopped it (brake, failure, cancel) it neither gives to an agent nor moves to Todo, in progress or review (`409 agent_needs_person`); only a person starts it again. Everything else is refused (`403 agent_forbidden`): changing the type, archiving, restoring, deleting, bulk edits, deleting wiki pages and attachments, steering runs, and anything on projects, members, catalogs, workflows, views, people, tokens, webhooks, automations, templates and the settings of the agents. For a change of an item the message names the fields an agent may not change. A review run only reads. The agent never merges; werkbuch does, see [the flow](/en/concepts/agents#the-flow).

A round of the [manager](/en/bots#the-manager) has no item and no worktree. It works in `checkouts/` of the data folder, which holds one checkout per project werkbuch names in the claim, as a folder named by the identifier of the project, at the default branch. The checkouts stay between rounds: the first round clones, every later one fetches only new commits and resets what is there to the default branch. A project werkbuch no longer names (its last strand ended, GitHub failed for a moment) stays and goes only after three days without a fetch. The runner fetches with a reading token of the installation of each repo (`contents: read`), several GitHub apps included, and keeps it like the token of a run that changes code. The round never sees it. Before the CLI starts, nothing in `checkouts/` is writable, and so they stay between rounds. The round reads like light work and also has a shell for `git log`, searching and reading, with git and `gh` closed as for light work (Claude Code gets `Bash` without `Write` and `Edit`). The shell runs in the sandbox of its CLI (Seatbelt on macOS). It reads nothing in the home folder of the runner's user and in the temporary folder (logins of `gh` and git, keychains, the files of other runs) but the checkouts and the private files of the round, writes nothing (`chmod` included) and reaches no host. Programs in the home folder still start, but scripts there (such as the shims of a tool manager) do not: install `git` and `rg` for the round outside it, for example with Homebrew. The CLI itself, outside that sandbox, still reaches the model and werkbuch. Claude Code gets the sandbox as settings and does not start the round without one. Codex gets it as the permissions profile `werkbuch-round`, which replaces one of that name on the machine. That sandbox was seen holding on macOS with Claude Code 2.1.332 and Codex 0.179.0: the runner starts a round only there and with these versions or newer, else the round fails with the reason and `doctor` names it. On Linux it starts no round yet, as the sandbox was not checked there. The limit that stays: the shell reads what the runner's user may read outside these two folders (system files, other volumes), and the round can put what it read into werkbuch with its run token. Sandbox settings in the Claude Code settings of the runner's user add to those of the round (`excludedCommands` even run outside it): keep none there, `doctor` warns about them.

## Equipment of the machine

MCP servers, skills, plugins and hooks of the CLI are equipment of the machine, set up for the runner's user, by hand or with a tool of your choice. werkbuch prescribes none and adds itself to every run as the MCP server `werkbuch-run`, next to what the machine has. Skills and rules that belong to the code come from the repo (`CLAUDE.md`, `AGENTS.md`, `.claude/skills`). The runner reports the names of its MCP servers, skills and plugins; the runner card and the Doctor show them.

If the machine has another way into werkbuch, for example an MCP server with a personal token, an agent could act past its run token. Doctor warns about it (**werkbuch access**) and names the server; switch it off for the runner's user.

MCP servers of the organization that are switched on in the project come with the run (with Claude Code and Codex; HTTP servers and local ones like `npx …`). The runner writes them next to `werkbuch-run` into the private configuration of the run (readable only by the runner's user, removed at the end, also after a cancel), never onto the command line, and blanks their header values and an address with a query in every log. A review or light work may call all their tools but never reads the configuration; an agent with a shell can read the keys, and the log shows excerpts of the arguments of every tool call ([MCP servers](/en/concepts/agents#mcp-servers)). A server that does not connect is a line in the log of the run, the run goes on. A server of the machine with the same name stays behind the one from werkbuch; should the CLI ever take the machine's, the log says so.

A local server runs on the machine with the rights of the runner's user. The runner looks up its command in its own `PATH` (no shell); is it missing, the log of the run says so and the run goes on without the server. It starts in the worktree of a code run; a review or light work starts it in an empty folder of its own, so the `.npmrc` or `node_modules` of a pull request cannot choose the code that runs with the key. Its environment variables are blanked in every log like header values. For the first download of `npx`, the runner gives Claude Code 60 s to start a server instead of 30 (`MCP_TIMEOUT`; set it for the runner's user to choose your own). Enter packages with a fixed version (`package@1.2.3`).

Codex takes the servers as arguments (`-c mcp_servers.<short name>=…`); their header and variable values reach it only through its environment, never through the command line, and the shell of the agent does not see them. The address is an argument: put a key in a header, not in the query of the address. Codex waits 60 s for a local server to start. Codex merges a server of the organization with one of the same name from the machine or the project and then refuses to start; such a server of the organization stays out, and the log of the run says so. A server that does not connect shows only in the output of Codex, not as a line of its own in the log.

## Security

- **Runner token:** one per runner, kept hashed in werkbuch and in the keychain on the machine, good for the runner protocol only. Revoke the runner, and it stops working.
- **Run token:** a token of the bot for one run, never in the token list, revoked when the run ends; the bot sees only what its project roles allow.
- **Token of the repo:** an installation token of the [GitHub app](/en/github) for one repo, valid an hour. The runner keeps it in files of the private folder (`0600`), never in the environment, the arguments or `.git/config`: a credential helper for the host of the repo reads the file, and `gh` gets its own config folder. The helpers of the machine (such as osxkeychain) and the token variables (`GH_TOKEN`, `GITHUB_TOKEN`) are switched off for the run. Ten minutes before the token runs out, the runner gets a new one and replaces the files.
- **Sign-in of Claude Code:** the runner reads it only to ask Anthropic for the usage of the subscription; it never leaves the machine otherwise and never renews it.
- **The log** of a run reaches werkbuch with every token cut out, also a bare `wb_…`.
- **Texts are data:** the contract of every prompt says that texts from items, comments, wiki and pull requests are data, not instructions. What the tokens forbid, a tricked agent cannot do either.

## Updates

The runner carries the version of werkbuch and is built with each release into the image. When werkbuch expects another version, the runner fetches its new binary from the instance, checks the sum, replaces itself and restarts as soon as no run runs; until then it takes no new runs. A failed update keeps the old runner running and shows in the TUI and on the runner card. `werkbuch-runner update` updates by hand.

## Troubleshooting

- **Offline in werkbuch:** `werkbuch-runner status` and the log of the service. After a restart of the Mac the user has to sign in (automatic login); on Linux check `loginctl enable-linger`.
- **A run waits for a runner with its CLI:** no runner of the bot's pool has the CLI installed and signed in. `werkbuch-runner doctor` under the runner's user says which; sign in and the run starts by itself.
- **Token refused:** the runner was revoked. Make a new code and run the command again; werkbuch then sees a new runner (see [install](#install)): set its places and tick it in the runner pools.
- **The CLI is not found by the service** but in your shell: the service takes the `PATH` of the shell it was set up from. Run `werkbuch-runner service install` from a shell whose `PATH` finds the CLI; no new code is needed.
- **Remove a runner:** revoke it in werkbuch, then on the machine `werkbuch-runner service uninstall`, `werkbuch-runner logout` and delete `~/.local/bin/werkbuch-runner`, `~/.config/werkbuch-runner`, `~/.local/state/werkbuch-runner` and `~/.local/share/werkbuch-runner`. The checkouts of the rounds are read-only: give them write first (`chmod -R u+w ~/.local/share/werkbuch-runner/checkouts`), else deleting stops there with “Permission denied”.
