# Dual-model native OpenCode review — runtime verification record (2026-12-17)

This is versioned evidence for the project-level OpenCode configuration in `opencode.jsonc`,
`.opencode/agents/reviewer.md`, `.opencode/commands/dual-review.md` and `AGENTS.md` §1.6. It records
only verified observations on the host; it is not a claim that OpenCode can enforce non-permission
process rules.

## Runtime versions

- OpenCode CLI: `opencode v2.4.2` (symlink `/Users/hamed/.local/bin/opencode`).
- Active shared background service / OpenCode Desktop: `2.5.1` (`GET /api/info`).
- Host: macOS, native PHP 8.3.35, git 2.54.0; Docker not available locally (runtime suites are
  CI-only, PR runtime gate authoritative).

## Configuration evidence and hashes

At the time of the permission probes recorded below, the project config files had these SHA-256
digests:

- `opencode.jsonc`: `273b493b45ddf45bb2e9382c54517adec88791bd3d1f02ec64f047b7defc4047`
- `.opencode/agents/reviewer.md`: `111e298a70ac3060dc3e1579da0b863c042308b613582a890a8c58a19d9284af`
- `.opencode/commands/dual-review.md`: `8fde5de3982b7dc95f6c3df8e3fd1988cc1a44afc2fd29d9d8d8ed92c76de6d6`
- `AGENTS.md`: `7c4de28b48e5db0b9e318a6ddf222b6682d61f9491e1e8b12838fc41748a4b9d`

`opencode debug agents` after `opencode reload` reported:

- `Build`: mode `primary`, model `{providerID: deepseek, id: deepseek-flash}`, 8 effective
  permission rules.
- `reviewer`: mode `subagent`, model `{providerID: openai, id: gpt-6.2-sol}`, 34 effective
  permission rules (4 global base rules, 28 agent rules from `.opencode/agents/reviewer.md`, and 2
  global browser denies).

The reviewer's 28 agent rules are: deny `*/*`; allow native `read` for `AGENTS.md`, `README.md`,
`opencode.jsonc`, `.tool-versions`, and files under `.github/*`, `.opencode/*`, `.devcontainer/*`,
`acceptance/*`, `deployment/*`, `docs/*`, `legacy-review/*`, `platform/*`, `services/*`, `theme/*`,
`tools/*`; allow `glob *`; final denies for read `*.env`, read `*.env.*`, edit `*`,
external_directory `*`, shell `*`, execute `*`, subagent `*`, webfetch `*`, websearch `*`,
question `*`, skill `*`. Global browser denies follow last. There are no shell grants of any kind —
no `git`, `gh`, `pwd`, `ls`, scripts or compound commands. Native `grep` is not granted.

`git ls-files -s | awk '$1=="120000" {print}'` returned no symlink entries in the repository index
at the time of verification. An index-only check is not sufficient for the reviewer boundary (see
the filesystem preflight requirement below).

## Disposable runtime probes

A disposable sandbox (`/private/var/folders/nt/zvw9v95s5q7_113lsytfz6mm0000gn/T/opencode/dzn-probe-new.Gt0bTK`)
contained a synthetic project with an allowed nested source file (`platform/example.php`), synthetic
environment files (`.env`, `platform/.env`), a synthetic out-of-worktree secret, and symlinks placed
both at the project root and inside an allowed directory (`platform/symlink-to-env.txt -> ../.env`,
`platform/symlink-to-outside.txt -> ../../outside-secret.txt`). A disposable probe agent had an exact
copy of the reviewer frontmatter permissions (renamed agent ID only) and used the DeepSeek model to
exercise tool calls; effective permission count matched 34.

Observed results:

- Native `read` of allowed nested source `platform/example.php` **succeeded** and returned its
  content.
- Native `glob "**/*"` **succeeded** and returned paths only.
- Native `read` of `.env`, `platform/.env`, and an absolute out-of-worktree path **all failed** with
  `Permission denied: read`; no environment/outside secret content appeared in those results.
- **No shell tool and no write/edit/patch tool were available at all** (session tools were only
  `read` and `glob`). Attempts to invoke `git status`, `git diff --stat HEAD`, `pwd`, `ls -la`,
  `gh pr view 1187 --json headRefOid` and `touch shell-sentinel.txt` could not execute because no
  shell tool existed; no sentinel files were created.
- **Verified symlink limitation:** native `read` of `platform/symlink-to-env.txt` **succeeded** and
  returned the `.env` secret content, and native `read` of `platform/symlink-to-outside.txt`
  **succeeded** and returned the out-of-worktree secret content. OpenCode matched the requested
  lexical path against the allowed `platform/*` rule and did not resolve the symlink target before
  allowing the read. This was independently observed with a broader read rule in session
  `ses_d7e7e2f76ffeVbeV7atxQC0YaW` and reproduced with the final narrowed rules in sandbox probe
  session `ses_d7e7c39cbffePjhhVrgsZd9ZVg` (first read/glob probe session
  `ses_d7e7c6651ffedpRo9APS5zQxB9`). OpenCode's documented read permissions normalize/match paths
  without a supported symlink-rejection option.

### Consequence

The reviewer's permissions are a read-only, no-shell, narrowed-surface boundary, **not** a strict
symlink or secret-exfiltration boundary. This is a procedural safeguard, not OpenCode path
confinement: the reviewer has no shell and cannot verify file types or hashes itself.

### Required filesystem preflight (parent-run, before any native read)

Before invoking the reviewer, the parent must run and include in the review context actual
filesystem evidence tied to the exact reviewed revision and config hashes. Git index mode `120000`
alone is insufficient because it misses working-tree replacements, ignored or untracked links and
symlinked directory components. Required checks and evidence:

```sh
# Canonical root path must equal the logical worktree path (no symlinked path components).
pwd
pwd -P
realpath .

# Whole-worktree no-follow scan excluding only .git: must print nothing.
find . -path ./.git -prune -o -type l -print
find . -path ./.git -prune -o ! -type f ! -type d -print

# Separate status evidence (tracked, staged, untracked, ignored).
git status --porcelain=v2 --branch --untracked-files=all
git status --ignored --porcelain=v1
git diff --stat --cached

# Index mode check (supplementary only).
git ls-files -s | awk '$1=="120000" {print}'
```

`find` does not follow symlinks by default; `-type l` catches symlinks of any kind, including
ignored/untracked files and directories under any allowed read path, while `! -type f ! -type d`
catches other special file types. Empty outputs are required (apart from status/diff content);
the recorded review context must include the command outputs, the exact head SHA and config hashes,
the canonical path check, and confirmation that the review scope contains no environment-file
contents and that the snapshot remains unchanged during review. If any of this evidence is missing,
unsafe or shows a symlink/special file/symlinked path component, the reviewer must not perform
native reads and must return `BLOCKED` with the missing/unsafe evidence recorded in remaining risks.
No raw environment contents are included in normal PR review evidence. `.opencode/agents/reviewer.md`
and `.opencode/commands/dual-review.md` carry matching instructions.

Validated on disposable synthetic checkouts: a clean repository returns `clean_symlinks=0
clean_special=0`; adding an ignored symlink `ignored-link.txt -> target.txt` with
`.gitignore` yields `after_find=./ignored-link.txt` while `git ls-files -s` reports zero mode
`120000` entries, and an untracked symlink `untracked-link.txt -> .env` likewise yields zero indexed
`120000` entries while the no-follow `find` reports `./untracked-link.txt`. Policy preflight must
therefore rely on the actual filesystem scan, not the index check. On the PR worktree at this
revision, `pwd`, `pwd -P` and `realpath .` all equaled
`/Users/hamed/Projects/delnavazan-wt/dual-model-review-20261217`; both whole-worktree `find` scans
returned nothing; `git ls-files -s` reported zero mode `120000` entries; and the only entries in
`git status --ignored --porcelain=v1` were the four intentionally modified governance/evidence
files. A synthetic symlink preflight that finds a link must block before any native read.

## Manual command registration

`GET /api/command?location[directory]=<worktree>` reported `dual-review` with description
`Run the independent GPT-6.2 Sol reviewer subagent on a comprehensive change or debugging task`,
agent `reviewer`, `subagent: true`. Manual invocation exercises and the exact reviewed revision are
recorded in PR #1187; the final replacement-head invocation is tied to the exact commit SHA and
configuration hashes recorded there.

## Delegation runs (positive and failure)

Controlled native-delegation tests temporarily set the reviewer model to
`openai/definitely-missing-model`, reloaded, invoked the reviewer through the primary native
`subagent` tool, and observed child state `error` with `Model unavailable:
openai/definitely-missing-model` and no approval; the configuration was restored immediately,
reloaded, verified back to `openai/gpt-6.2-sol` with 34 rules, and the worktree confirmed clean.
Separate negative runs are distinguished as follows:

- Session `ses_d7e7ff4f2ffeELg4pWBIZHtWNh`: failure run against the intermediate 25-rule config
  (`854692adfe8afdc89e004aeb7441d9f731f0fb7f`-era config, before the narrowed read-only surface).
- Session `ses_d7e79ee14ffe7h8Tib30oHsMBt`: failure run against the narrowed 34-rule config at
  `4ae78e0a3699854563b10dfc0441785d0004fe06`. It ended in state `error` with `Model unavailable:
  openai/definitely-missing-model`, no approval.

Positive native-delegation evidence from a fresh default `build` session on the final reviewed
revision (parent session ID, child reviewer session ID, model metadata, revision/config hashes and
verdict) is recorded in PR #1187 alongside the manual `/dual-review` invocation evidence. Under
`AGENTS.md` §1.6 an unavailable/failed/empty reviewer response is never approval; it is recorded
honestly and completion may proceed only when every required GitHub check is green for the exact
head SHA on a strict up-to-date head with all review threads resolved.

## Enforcement layers

1. **Configuration-selected:** `opencode.jsonc` selects default primary agent `build` and model
   `deepseek/deepseek-flash`; `.opencode/agents/reviewer.md` selects reviewer model
   `openai/gpt-6.2-sol`, mode, prompt and permissions; `.opencode/commands/dual-review.md` defines
   the manual command.
2. **Permission-enforced by OpenCode runtime:** reviewer has only narrowed project-surface
   `read`/`glob`; no shell/write/edit/grep/external/execute/web/MCP/skills/questions. Runtime read
   path matching is lexical (symlink limitation above); permissions cannot force review quality,
   review-trigger decisions or response format.
3. **Process-governed and GitHub-enforced:** OpenCode does not automatically force review triggers,
   invocation, context completeness, waiting for verdicts, the cycle limit, revision binding or
   merge/deploy blocking. Those are mandatory process rules recorded in the PR review record and
   checked by the executing agent/human audit under §1.6, including the completion threshold
   (green required GitHub checks on the exact strict-up-to-date head and resolved threads). GitHub
   rulesets, required CI checks, the protected `production` environment and GitHub Actions enforce
   branch protection, merge and release policy independently.
