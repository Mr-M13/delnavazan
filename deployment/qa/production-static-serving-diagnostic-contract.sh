#!/usr/bin/env bash
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
workflow="$ROOT/.github/workflows/diagnose-production-static-serving.yml"
diagnostic="$ROOT/deployment/qa/production-static-serving-diagnostic.sh"
need(){ grep -Fq -- "$2" "$1" || { echo "FAIL $1 missing required diagnostic boundary: $2" >&2; exit 1; }; }
bash -n "$diagnostic"
need "$workflow" 'environment: production'
need "$workflow" 'persist-credentials: false'
need "$workflow" 'refs/heads/main'
need "$workflow" 'git rev-parse HEAD'
need "$workflow" 'bash deployment/qa/production-static-serving-diagnostic.sh "$COMMIT_SHA"'
need "$diagnostic" 'get_stylesheet_directory()'
need "$diagnostic" 'get_stylesheet_directory_uri()'
need "$diagnostic" 'WP_CONTENT_DIR'
need "$diagnostic" 'realpath "$root"'
need "$diagnostic" 'HTACCESS_RULE'
need "$diagnostic" 'PUBLIC_ASSET'
need "$diagnostic" '--skip-plugins --skip-themes'
if grep -Eiq '\b(db export|db import|maintenance-mode|DELETE FROM|wp_update|wp_insert|rsync|scp .*deploy)' "$diagnostic"; then
  echo 'FAIL production static diagnostic must remain read-only' >&2
  exit 1
fi

need "$diagnostic" 'bash -s -- "$ROOT_REL" "$THEME_REL"'
need "$diagnostic" 'for rel in wp-content wp-content/themes "$theme_rel"'
if grep -Fq 'VHOST_DOCUMENT_ROOT=' "$diagnostic"; then
  echo 'FAIL static diagnostic must not print DocumentRoot values' >&2
  exit 1
fi
need "$diagnostic" 'VHOST_DOCUMENT_ROOT_PRESENT=yes'
need "$diagnostic" 'HTACCESS_RULE path=$file directive='
if grep -Fq '| tee' "$workflow"; then
  echo 'FAIL static diagnostic workflow must not tee output to Actions logs' >&2
  exit 1
fi
need "$workflow" '> "$RUNNER_TEMP/production-static-serving-diagnostic.txt"'
need "$workflow" 'retention-days: 7'
echo 'PASS production static serving diagnostic contract'
