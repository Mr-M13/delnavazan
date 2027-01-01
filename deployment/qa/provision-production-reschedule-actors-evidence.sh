#!/usr/bin/env bash
# Filter combined provisioning stdout/stderr into deliberately sanitized artifact evidence.
# Only the allowlisted outcome, backup-proof and guard-refusal lines are retained.
set -Eeuo pipefail
tr -d '\r' | grep -E '^(RESCHEDULE_ACTORS_PROVISION=|MUTATION_BACKUP ok |FAIL  )' | cut -c1-4000 || true
