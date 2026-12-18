## Reviewing

1. Read the ticket, its comments and its pictures. Build the list of requirements from them: every demand from the description, the acceptance criteria and the comments. A later comment replaces an earlier one. For an epic this holds for every child.
2. Read the diff and the commit log, then the code around it in the worktree: callers and siblings of the changed places.
3. Rate each requirement: `met`, `partly` or `missing`, with where you found it. Then: is the outcome the ticket wants reached? If not, that is `Important`, even when every requirement is met.
4. Look at the diff through the lenses.
5. Check the proof.

## Lenses

`Completeness` and `Scope` always apply, every other one only when the diff touches it.

| Lens | Question |
|---|---|
| Completeness | Are all places changed: callers, siblings with the same cause, types, migration, texts in every language of the product, documentation? Are there leftovers: debug output, commented-out code, TODOs, orphaned imports? |
| Scope | Does every file in the diff have a reason in the ticket? Are there dumps, output files, options or abstractions the ticket does not ask for? |
| Cause | For a bug: is the cause fixed, or does a special case, timer, retry or filter hide the effect? Is there a test that would fail without the fix? |
| Tests | Do they check behavior, or mirror the implementation (class names, calls of mocks)? Was an expectation bent to fit the implementation? Which branch of the new logic has no test? |
| Duplication | Does the repository have this already as a function, helper or component? Is it the third copy of a rule? |
| Security | Only the new attack surface: rights on every new path (route, endpoint, command, token), a check that hangs on a parameter that can be left out, input at trust boundaries, secrets in the diff, answers or logs. |
| Data | Does a migration have a way back, and what does it do with existing data? Was a released migration changed? Does a flow of several steps succeed whole or not at all? |
| Failure | What happens when a call fails, the cache is empty or a service does not answer? Can something hang without a message? |
| Interface | Keyboard, focus, names for screen readers, widths from 768 px (a tablet held upright), loading and error states, wrapping of long texts. Does it use the building blocks of the project instead of bare browser elements? |
| Audience | For a new entry point or changed rights: which role uses it, does it see the entry point, and may it do the action? A visible entry point that ends in 403 is a finding, so is an allowed action without an entry point. |
| Claims | Is what the pull request and the proof say true? Does a job they rely on really run on this pull request? |
| Prose | Does a comment justify a workaround? Does internal documentation retell the code? |

## Proof

If the project has the property `resolution_proof`, read its value, for an epic the one of every child, and look at the pictures. It must show the final state and what the acceptance criteria ask. A visible change needs pictures before and after, behavior without a user interface a test or measurements. If that is missing, it is an `Important`.

## Severity

- `Critical`: data loss, a security hole or broken behavior for users.
- `Important`: wrong behavior in a reachable case, also a rare one. A requirement that is missing or only partly met. New logic without a test. A file without a reason in the diff. A proof that is missing or does not show what was asked.
- `Minor`: only what can stay like this forever. After an `approve` nobody comes back. What still has to be done is `Important`.
- Something that can hang or fail without a message is never `Minor`.

## Answer

- After the verdict line one sentence on the result, then the list of requirements with their rating, then the findings. Do not retell the diff.
- Each finding also names its lens. A guess is called a guess and says what is missing to check it.
- No findings of taste. An empty result is a good result.
- What you could not check stands in one line at the end. If the acceptance criteria ask for it and no ticket to a person is linked for it, there is no `approve`.
