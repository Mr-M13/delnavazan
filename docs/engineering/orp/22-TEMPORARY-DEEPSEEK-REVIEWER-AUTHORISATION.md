# DZN-ORP-001 — Temporary DeepSeek independent reviewer authorisation

**Authorisation date:** 2026-12-24
**Authorising authority:** Academy Administrator
**Status:** temporary governance arrangement while the primary OpenAI GPT-6.2 Sol reviewer is unavailable due to its weekly usage limit (expected reset approximately two days from 2026-12-24).
**Model amendment (2026-12-24):** by subsequent Administrator instruction, temporary reviews must use **DeepSeek V4.1 Flash 1214 max (`deepseek/deepseek-flash#max`) only** from that point until ChatGPT becomes available. The earlier `deepseek/deepseek-v4-pro#max` temporary substitution model is superseded for future reviews; earlier verdicts remain recorded as temporary substitution with their exact model. Verdicts under this amendment are labelled **DeepSeek independent-session review (temporary substitution)** on `deepseek/deepseek-flash#max`.

## 1. Authorised arrangement

The primary ChatGPT independent reviewer reached its weekly usage limit. The Academy Administrator authorised temporary use of a separate OpenCode DeepSeek session as the independent reviewer for the ORP during this period, with these conditions:

- dedicated, fresh OpenCode session with isolated context;
- DeepSeek V4.1 Flash 1214 max (`deepseek/deepseek-flash#max`) only, per the 2026-12-24 model amendment (superseding the earlier `deepseek/deepseek-v4-pro#max` selection);
- separation between implementation and review responsibilities;
- read-only access to relevant source, exact revision, requirements, tests and evidence;
- no ability for the reviewer to modify the implementation;
- independent investigation rather than reliance on implementer conclusions;
- existing review standards, required CI checks and production safeguards preserved;
- temporary verdicts recorded accurately as **DeepSeek independent-session review (temporary substitution)**, never as GPT-6.2 approvals;
- temporary authorisation does not waive findings, testing requirements, production safeguards or programme acceptance criteria.

## 2. Minimum configuration adjustment

- New project agent `.opencode/agents/deepseek-reviewer.md` (`mode: all`, so it can run as a dedicated primary read-only OpenCode session or as a read-only subagent) mirrors the primary `reviewer` deny-by-default read-only permission array and evidence/preflight rules, uses model `deepseek/deepseek-flash#max` per the 2026-12-24 model amendment, and identifies itself explicitly as a temporary DeepSeek independent-session reviewer.
- Root `opencode.jsonc` allows delegation to `deepseek-reviewer` in addition to `reviewer`.
- `.opencode/agents/reviewer.md` and the primary GPT-6.2 Sol configuration are unchanged; primary review automatically resumes when ChatGPT access returns. No other workflow, CI, production or agent-permission control is changed.
- AGENTS.md §1.6 records this temporary exception and the non-waiver/non-GPT-approval labelling rule.

## 3. Reviewer operating rules

- Use a fresh isolated session per review unit with exact reviewed revision, base revision, complete sanitized diff (environment-file contents excluded), actual-filesystem no-follow preflight evidence with captured exit status and stderr diagnostics, config hashes, whitespace/status evidence, exact-head CI/check results and prior finding dispositions.
- The reviewer remains read-only: native `read`/`glob` only, no shell, Git, GitHub CLI, edits, subagents, web, MCP, skills or questions. It inspects actual worktree files and tests; it does not modify implementation. Parent-supplied sanitized evidence remains procedural because OpenCode lexical path matching does not resolve symlinks.
- Verdicts (`APPROVED`, `CHANGES_REQUIRED`, `BLOCKED`) apply only to the exact reviewed revision. `APPROVED` applies only to that revision; missing/failed responses are never approval. Record the model/agent identity, child session ID and authority label in the PR/review record.
- Production remains read-only for the execution session; no direct production write/deploy/secret access or unauthorised dispatch is permitted.

## 4. Immediate review priorities

1. Consolidated retrospective review of merged PRs #1323–#1329 against the current integrated `main` revision (recording control plane, deploy lock, backup retention docs, diagnostic redaction, worker health, production workflow safety, Stage B evidence/register update).
2. Review remaining WP-C3 §7.2 and WP-D5 observations (including `(a)`–`(s)`).
3. Identify unresolved defects, regressions, architectural inconsistencies and unsupported assurance claims.
4. Independently assess remaining Phase 1 gate requirements.
5. Continue reviewing new ORP work packages as required.

The temporary reviewer does not close findings or pass the Phase 1 gate by itself; all 38 ORP findings remain OPEN until applicable review/gate requirements are satisfied.

## 5. Return to the primary reviewer

When ChatGPT reviewer access returns:

1. Restore `openai/gpt-6.2-sol` as the primary independent reviewer (the `reviewer` configuration remained unchanged throughout).
2. Conduct a consolidated cross-model review of high-risk changes and material decisions approved during the temporary substitution, reusing existing evidence rather than repeating the entire audit.
3. Resolve any substantive discrepancies before relying on or closing the affected findings.
4. Retire or retain the temporary `deepseek-reviewer` configuration only through a separate governance PR; until retired it must not be presented as the primary reviewer.
