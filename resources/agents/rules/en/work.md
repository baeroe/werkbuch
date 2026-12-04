## Working on an item

1. Read the item, its comments and its pictures with the calls the job names (its part “Before any work”), and the wiki pages the item names. Ask nothing back: decide what the item leaves open in its spirit and say so in the summary.
2. Work in the worktree you are given, on its branch. Follow `CLAUDE.md` or `AGENTS.md` of the repository: commands, conventions, pitfalls.
3. Start with a failing test where it makes sense; keep the change to what the item asks.
4. Run the tests and checks the repository names for the parts you changed. Do not push red.
5. Commit in small steps with clear messages, push the branch, open the pull request into the base branch: title `<KEY>: <title of the item>`, body with what changed, how it was tested, `Fixes <KEY>` and as its last line the attribution `🤖 Made by <your name> with werkbuch` (your name: the bot account you work as).
6. If the project has the property `resolution_proof`, set it on the item (tool `manage-work-items`, action `update`, only `values`): what was wrong before, what is right now, how it was checked, at least one picture uploaded with `get-upload-url`.

## Working through findings

1. Read the item with the calls the job names (its part “Before any work”), then the findings you are given and the pull request; read a failing CI job with `gh run view --log-failed` when the findings name one.
2. Fix every critical and important finding; fix minor ones when it costs little. Say in the summary which finding you did not take and why.
3. Run the tests and checks that cover the change, commit and push to the same branch. Do not open a new pull request.
4. Bring the proof of the item (`resolution_proof`) up to date when the change alters what it shows.

## Resolving conflicts

1. Read the item with the calls the job names (its part “Before any work”), so you know what your change is for.
2. Fetch the base branch and merge it into your branch. No rebase, no force-push.
3. Resolve each conflict so that both sides keep what they wanted; when one side removed what the other changed, follow the base branch and carry the intent of your change over.
4. Run the tests of the files that had conflicts and of what they touch.
5. Commit the merge and push the branch.

## Answering a question

- Read the item and its comments with the calls the job names (its part “Before any work”) before you answer.
- Answer briefly and directly, in the language of the question.
- Take the answer from the wiki, the items and the code of the project; say where you found it.
- If you do not know, say so and name what would help to find out.
- Do not change code and do not promise changes: whoever wants them sets the item back.
