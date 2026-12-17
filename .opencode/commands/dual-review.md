---
description: Run the independent GPT-6.2 Sol reviewer subagent on the current implementation
agent: reviewer
subagent: true
---

You are being invoked manually as the independent Delnavazan reviewer subagent.

Review context supplied by the operator:
$ARGUMENTS

Independently inspect the repository, branch, revision, implementation, tests and applicable governance requirements before returning the required verdict report. If the supplied context is incomplete, inspect the current branch and working tree and state exactly what you reviewed and what context is missing in remaining risks.
