# Bots

A bot is an account for a script or an AI agent. It has no login and no password. It works through tokens, over the [MCP server](/en/mcp) and the REST API. Otherwise it behaves like a person: it can be a member of projects, get items assigned and appears in the history under its own name. The interface calls every bot "Bot", even when it belongs to a person.

This page covers the basics, how a [webhook](/en/webhooks#agents) wakes an agent and how the agent then works over [MCP](/en/mcp).

## Create a bot

Only org admins create bots: **Settings → Bots → Create bot**.

- **Name** is what people see.
- **Handle** has 3 to 32 characters (a–z, 0–9 and hyphen) and is unique among all accounts. People mention the bot with it, for example `@kira`.
- **Description** says what the bot is for, so others know why it exists.
- **Responsible person** is the person to turn to when the bot does something unexpected. By default that is you.

Bots have no e-mail address, and they get no notifications; mentioning a bot or assigning it an item sends the webhook events `bot.mentioned` and `bot.assigned` instead (see below). A bot cannot be the lead of a project; the lead is always a person.

## Give it access

A bot sees and does only what its roles allow, like a person. The organization role of a new bot is member. To let it work in projects, an org admin uses **Choose projects** on its card under Bots: either **All projects, also future ones**, which makes it a member of every project that is not archived and of every project created or restored later (a bot deactivated meanwhile joins the ones it missed once it is reactivated), or the projects ticked there (none ticked is no project), each with the role chosen there. Unticked projects lose the bot. A project lists such a bot among its members with a note, for org admins with a link to this setting; it cannot remove a bot that is in all projects. The same setting is `GET` and `PUT /api/v1/bots/{user}/projects` (`all`, `role`, `project_ids`). Org admins can change the role of a bot like that of a person, and deactivate it.

## Tokens

A bot works with a token. Only org admins create tokens for bots: open the bot in the settings and choose **Create token**. A token has a name, abilities and an optional expiry date. werkbuch shows it only once, right after you created it, so copy it then. If it is lost, revoke it and create a new one.

The abilities are `read`, `write` and `mcp`; see [roles and permissions](/en/concepts/permissions#tokens). Give a bot only what its job needs, and one token per script, so you can revoke them one by one. Tokens can only be created from the interface, not with another token.

Deactivating a bot deletes all its tokens. Activating it again does not bring them back.

## Wake an agent

An agent of your own, without a [runner](/en/runner), learns about its work through a [webhook](/en/webhooks) that is set to **Only for one bot**. Such a webhook gets `bot.assigned` when someone else assigns an item to the bot (a bot that takes an item itself gets none), `bot.mentioned` when someone mentions it with `@handle`, and the changes and comments of items assigned to it, each with the item in `data`. It gets them only while the bot is active and sees the project: remove the bot from a private project, and its webhook hears nothing more from there. Like everything else, `data` is written for the bot, so it never names an item the bot may not see.

The agent then works with a token of its bot over [MCP](/en/mcp#agent-scenario); the token needs `mcp`, `read` and, to change anything, `write`. `whoami` tells it which account the token belongs to, `work-items:get` reads the item (the description as Markdown), `manage-comments:add` reports what it did and `manage-work-items:transition` moves the item on. Every change shows up in the history under the name of the bot, with `via: mcp`. A script without an MCP client does the same over the [REST API](/en/api): `GET /api/v1/me`, `GET /api/v1/work-items/{item}`, a comment and a transition.

## Work as an agent

A bot can work as an agent: whoever assigns it an item starts a run on a [runner](/en/runner), a Mac or Linux machine of yours with Claude Code or Codex, and werkbuch takes the item through pull request, CI, review and merge. Org admins switch it on at the bot: **Settings → Bots → Set up agent**: on or off, the runner pool (none ticked: every runner), the CLI with the runners that have it installed and signed in, the default model and a model per kind of run (work, review; "As default" takes the default model), and its **Description**: who the bot is and how it works, in Markdown, the second layer of every one of its prompts right after the contract (see [prompt and rules](/en/concepts/agents#prompt-and-rules)). Empty, there is none. The page lists the projects the bot is a member of and says where it does not work and why. The default bot and a bot without a responsible person cannot be agents.

How agents work, what they may do and what a person does in between is under [Agents](/en/concepts/agents); the machine under [Runner](/en/runner), the repos under [GitHub](/en/github).

## Start agents

A bot with a token of its own, a script that plans the work of the team for example, starts no agent by default: what it assigns to an agent stays where it is. Org admins switch it on at the bot: **Settings → Bots → Edit → May wake agents**; the card of the bot shows **Wakes agents**. Over REST and MCP it is `wakes_agents` of `PATCH /users/{user}` (`manage-people:update-user`), only for bots and only by org admins; a bot cannot switch itself on.

A bot switched on starts an agent the way a person does: it assigns an item in Todo to the agent, moves an item of the agent to Todo, or creates one in Todo with the agent as assignee. An item in the backlog or one that is blocked waits as it does for a person. The run and the history of the item name the bot. Against loops it counts like an agent: starting a ticket the first time is free, waking a ticket again that a strand worked on before counts as a round of the [brake](/en/concepts/agents#brakes), and a ticket werkbuch or a person stopped it does not start again (`409 agent_needs_person`, also for **Start again**). The switch gives no rights: what the bot may not do in the project it may not do with it either. Tokens of runs and templates do not depend on it. **Start again** at a stopped ticket no bot may, switched on or not. With comments a bot switched on asks, wakes and steers agents as well, limited per item, see [comments of bots](/en/concepts/agents#comments-of-bots).

## The manager

One bot of the organization can be the manager: it keeps the agents going and the backlog empty. Org admins choose the role at **Settings → Bots → Set up agent → Role**, **Developer** (the default) or **Manager**. An organization has one manager at most; naming a second one is refused until the first is a developer again. The manager always wakes agents: the role switches **May wake agents** on, and it stays on as long as the bot has the role. When the role goes, the switch stays as it is. A manager that is deactivated is a developer again, so another bot can take the role. Its model is chosen as for every agent, Sonnet unless you choose another one.

Two settings of the organization belong to it under **Settings → General → Manager**: **Minutes between rounds** (5 to 1440, default 15) and **Project for bugs of werkbuch**, where it files a bug when werkbuch itself misbehaves (default none). Per project, under **Project settings → Agents → Manager**, project admins choose whether **The manager keeps the backlog** (default off) and how many assigned items not yet started a developer bot may wait with (**Waiting items per developer bot**, 1 to 50, default 5).

Over REST and MCP these are `role` of `PUT /bots/{user}/agent` (`manage-agents:save-config`), `manager_interval` and `werkbuch_project_id` of `PATCH /organization` (`manage-organization:update`), and `manager_backlog` and `manager_max_waiting` of `PUT /projects/{project}/agents` (`manage-agents:save-project-agents`). Each one left out keeps its value.

## The default bot

Every organization has one default bot, named "Automation". Automations and the schedules of templates act on its behalf, so their changes show up in the history under its name.

The default bot is an **org admin**, and that is intended: an automation has to be able to act in every project. That makes its tokens powerful. A token always acts with the rights of its account, so **a token of the default bot has admin rights everywhere**. The interface warns you when you create one. Create such a token only when you need it, and treat it like an admin password.

You can rename the default bot. Its role stays admin, it stays active, and you cannot deactivate it. It is not a member of any project unless you add it to one explicitly.
