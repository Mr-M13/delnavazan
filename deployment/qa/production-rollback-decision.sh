#!/usr/bin/env bash
# Guarded automatic-rollback decision for a deployed production release.
# Automatic file rollback is permitted only for a confirmed post-deploy smoke
# failure when the deployment completed and its database schema/migrations are
# unchanged. Irreversible or schema-changing migrations are never rolled back
# automatically; those stay in maintenance mode for an operator restore.
set -Eeuo pipefail
fail(){ printf 'FAIL %s\n' "$1" >&2; exit 2; }
[[ $# == 4 ]] || fail 'usage: production-rollback-decision.sh <smoke-primary> <smoke-confirmation> <db-compatibility> <deployment-committed>'
primary="$1"; confirmation="$2"; db="$3"; committed="$4"
case "$primary" in success|failure) ;; *) fail 'smoke primary must be success or failure';; esac
case "$confirmation" in success|failure|skipped) ;; *) fail 'smoke confirmation must be success, failure, or skipped';; esac
case "$db" in unchanged|migrated|unknown) ;; *) fail 'db compatibility must be unchanged, migrated, or unknown';; esac
case "$committed" in yes|no) ;; *) fail 'deployment committed must be yes or no';; esac

if [[ "$primary" == success ]]; then
  printf 'ROLLBACK=none\nREASON=post_deploy_smoke_passed\n'
  exit 0
fi
if [[ "$confirmation" == success ]]; then
  printf 'ROLLBACK=none\nREASON=transient_primary_smoke_failure\n'
  exit 0
fi
if [[ "$committed" != yes ]]; then
  printf 'ROLLBACK=none\nREASON=deployment_not_committed\n'
  exit 0
fi
if [[ "$db" != unchanged ]]; then
  printf 'ROLLBACK=none\nREASON=database_changed_or_unknown_requires_operator_restore\n'
  exit 0
fi
printf 'ROLLBACK=app\nREASON=confirmed_smoke_failure_with_unchanged_database\n'
