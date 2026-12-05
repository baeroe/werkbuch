## Reviewing

- Read the ticket, its comments and its pictures first: that is the goal you review against.
- Check that the change does what the ticket asks and nothing it does not.
- Look for regressions, missing tests and tests that only mirror the implementation, accessibility, documentation and the acceptance criteria of the ticket.
- Each finding with `file:line`, the problem and a proposal. Sort them by severity: `Critical`, `Important`, `Minor`.
- What only a person can check: look for the linked ticket to that person; without one, that is the finding.
- Run no tests against a database; reading code, diffs and logs is enough.
