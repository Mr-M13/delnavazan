#!/usr/bin/env python3
"""Plan and (optionally) prune retired Telnyx WhatsApp templates.

This is the only code path that deletes a Telnyx WhatsApp template, and it is
deliberately narrow:

  - it validates the reviewed retired-template list offline and fails closed on
    any structural error, duplicate entry, wildcard or name that is still in the
    current manifest;
  - it can only list templates (GET) and delete one exact reviewed name/language
    pair (DELETE). There is no create, update, send or deploy verb;
  - it uses only TELNYX_API_KEY and TELNYX_WABA_ID, read from the environment and
    never echoed, so the key never appears in a command line or a log line;
  - a template that is absent is a skip, and any other non-2xx response fails
    closed;
  - it reports every provider template that is neither current nor retired, but
    never deletes it, so an unreviewed name needs a new reviewed list entry;
  - it writes a machine-readable per-template result so the run can be audited.

Modes:
  --validate-only  offline: validate the retired list against the current
                   manifest. No network, no credentials.
  --mode dry_run   list existing templates, then print and record what WOULD be
                   deleted. Deletes nothing.
  --mode apply     list existing templates, then delete only the matched retired
                   names with ~1s pacing.
"""

import argparse
import json
import os
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

API_BASE = "https://api.telnyx.com/v2"
ALLOWED_LANGUAGES = ("fa", "en")
REQUIRED_PROVIDER = "telnyx"
PAGE_SIZE = 250
DELETE_PACING_SECONDS = 1
NAME_PATTERN = re.compile(r"^delnavazan_[a-z0-9_]+$")
MAX_RETIRED = 200


def fail(message):
    sys.stderr.write("FAIL  %s\n" % message)
    sys.exit(1)


def load_json(path, label):
    try:
        with open(path, "r", encoding="utf-8") as handle:
            data = json.load(handle)
    except (OSError, ValueError) as exc:
        fail("cannot read %s %s: %s" % (label, path, exc))
    if not isinstance(data, dict):
        fail("%s root must be an object" % label)
    return data


def manifest_keys(manifest):
    templates = manifest.get("templates")
    if not isinstance(templates, list):
        fail("manifest must contain a 'templates' list")
    keys = set()
    for template in templates:
        if not isinstance(template, dict):
            fail("manifest template entries must be objects")
        name = template.get("name")
        language = template.get("language")
        if isinstance(name, str) and isinstance(language, str):
            keys.add((name, language))
    return keys


def validate_retired(retired_doc, current_keys):
    """Return the validated retired list, failing closed on any error."""
    if retired_doc.get("provider") != REQUIRED_PROVIDER:
        fail("retired-list provider must be %r" % REQUIRED_PROVIDER)
    retired = retired_doc.get("retired")
    if not isinstance(retired, list) or not retired:
        fail("retired list must contain a non-empty 'retired' list")
    if len(retired) > MAX_RETIRED:
        fail("retired list exceeds the reviewed maximum of %d entries" % MAX_RETIRED)

    errors = []
    seen = set()
    validated = []
    for index, entry in enumerate(retired):
        label = "retired[%d]" % index
        if not isinstance(entry, dict):
            errors.append("%s must be an object" % label)
            continue
        name = entry.get("name")
        if not isinstance(name, str) or not NAME_PATTERN.match(name):
            errors.append("%s name %r must be one exact delnavazan_*_fa name" % (label, name))
            continue
        language = entry.get("language")
        if language not in ALLOWED_LANGUAGES:
            errors.append("%s language %r must be one of %s" % (label, language, list(ALLOWED_LANGUAGES)))
            continue
        reason = entry.get("reason")
        if not isinstance(reason, str) or not reason.strip():
            errors.append("%s is missing a reason" % label)
            continue
        key = (name, language)
        if key in seen:
            errors.append("%s duplicates %s/%s" % (label, name, language))
            continue
        if key in current_keys:
            errors.append("%s %s/%s is still in the current manifest" % (label, name, language))
            continue
        seen.add(key)
        validated.append({"name": name, "language": language, "reason": reason.strip()})

    if errors:
        for error in errors:
            sys.stderr.write("FAIL  %s\n" % error)
        fail("%d retired-list validation error(s); nothing will be deleted" % len(errors))

    return validated


def api_request(api_key, method, path):
    """Issue one Telnyx API request. Returns (status, parsed_json_or_none).

    The Authorization header is built from the environment key and is never
    returned, logged or printed.
    """
    url = API_BASE + path
    headers = {
        "Authorization": "Bearer " + api_key,
        "Accept": "application/json",
    }
    request = urllib.request.Request(url, method=method, headers=headers)
    try:
        with urllib.request.urlopen(request, timeout=30) as response:
            raw = response.read().decode("utf-8")
            return response.status, _parse_json(raw)
    except urllib.error.HTTPError as exc:
        raw = ""
        try:
            raw = exc.read().decode("utf-8")
        except Exception:
            raw = ""
        return exc.code, _parse_json(raw)
    except Exception:
        # Any transport error fails closed without a traceback, so neither the
        # request URL (which carries the WABA id) nor the key can be surfaced.
        return None, None


def _parse_json(raw):
    if not raw:
        return None
    try:
        return json.loads(raw)
    except ValueError:
        return None


def _provider_error_detail(body):
    """A short, secret-free provider error detail for the per-template result artifact."""
    if not isinstance(body, dict):
        return ""
    parts = []
    for key in ("message", "detail", "title"):
        value = body.get(key)
        if isinstance(value, str) and value.strip():
            parts.append(value.strip())
    errors = body.get("errors")
    if isinstance(errors, list):
        for item in errors[:2]:
            if not isinstance(item, dict):
                continue
            for key in ("detail", "title", "message", "code"):
                value = item.get(key)
                if value is not None and str(value).strip() != "":
                    parts.append(str(value).strip())
    text = " · ".join(parts)
    return (" — " + text[:200]) if text else ""


def list_existing(api_key, waba_id):
    """Paginate every WABA template and return {(name, language): item}."""
    existing = {}
    page = 1
    while True:
        query = urllib.parse.urlencode(
            {"page[number]": page, "page[size]": PAGE_SIZE, "filter[waba_id]": waba_id}
        )
        status, body = api_request(api_key, "GET", "/whatsapp/message_templates?" + query)
        if status is None or status < 200 or status >= 300:
            fail("could not list existing templates (HTTP %s)" % ("unknown" if status is None else status))
        for item in (body or {}).get("data", []) or []:
            if not isinstance(item, dict):
                continue
            item_name = item.get("name")
            item_language = item.get("language")
            if item_name and item_language:
                existing[(item_name, item_language)] = item
        total_pages = int((body or {}).get("meta", {}).get("total_pages", 1) or 1)
        if page >= total_pages:
            break
        page += 1
    return existing


def delete_template(api_key, template_id):
    """DELETE one exact provider template id. Returns (result, status, detail)."""
    status, body = api_request(api_key, "DELETE", "/whatsapp/message_templates/" + urllib.parse.quote(template_id, safe=""))
    if status is None:
        return "refused", None, "transport error"
    if 200 <= status < 300:
        return "deleted", status, "ok"
    if status == 404:
        return "skipped", status, "already absent"
    return "refused", status, "status %s%s" % (status, _provider_error_detail(body))


def run_plan(validated, existing, mode, api_key, current):
    """Return the per-template results, unresolved names and summary counts."""
    results = []
    unresolved = []
    counts = {"delete": 0, "deleted": 0, "skip": 0, "refused": 0}
    for entry in validated:
        key = (entry["name"], entry["language"])
        item = existing.get(key)
        if item is None:
            results.append({"name": entry["name"], "language": entry["language"], "result": "skip", "status": None, "detail": "not present", "id": None})
            counts["skip"] += 1
            continue
        template_id = str(item.get("id") or "")
        if not template_id:
            results.append({"name": entry["name"], "language": entry["language"], "result": "refused", "status": None, "detail": "provider id missing", "id": None})
            counts["refused"] += 1
            continue
        if mode == "apply":
            result, status, detail = delete_template(api_key, template_id)
            results.append({"name": entry["name"], "language": entry["language"], "result": result, "status": status, "detail": detail, "id": template_id})
            if result == "deleted":
                counts["deleted"] += 1
            elif result == "skipped":
                counts["skip"] += 1
            else:
                counts["refused"] += 1
            time.sleep(DELETE_PACING_SECONDS)
        else:
            results.append({"name": entry["name"], "language": entry["language"], "result": "delete", "status": None, "detail": "would delete", "id": template_id})
            counts["delete"] += 1

    reviewed = {(entry["name"], entry["language"]) for entry in validated}
    for key, item in sorted(existing.items()):
        if key in reviewed or key in current:
            continue
        if not str(key[0]).startswith("delnavazan_"):
            continue
        unresolved.append({"name": key[0], "language": key[1], "category": item.get("category"), "status": item.get("status"), "id": item.get("id")})
    return results, unresolved, counts


def print_table(results, unresolved, counts, mode):
    print("MODE   %s" % mode)
    print("TOTAL  %d" % len(results))
    for key in ("delete", "deleted", "skip", "refused"):
        if counts.get(key):
            print("%-6s %d" % (key.upper(), counts[key]))
    for row in results:
        status = row["status"] if row["status"] is not None else "-"
        print("%-7s %-60s %s" % (row["result"].upper(), row["name"], row["language"] + " " + str(status)))
    if unresolved:
        print("UNLISTED %d (not deleted; absent from the manifest and the retired list)" % len(unresolved))
        for row in unresolved:
            print("UNLISTED %-60s %s %s %s" % (row["name"], row["language"], row.get("category") or "-", row.get("status") or "-"))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--manifest", required=True, help="path to whatsapp-templates.json")
    parser.add_argument("--retired", required=True, help="path to whatsapp-retired-templates.json")
    parser.add_argument("--mode", choices=("validate-only", "dry_run", "apply"), default="validate-only")
    parser.add_argument("--result", default=None, help="write a JSON result file for the job artifact")
    args = parser.parse_args()

    manifest = load_json(args.manifest, "manifest")
    current_keys = manifest_keys(manifest)
    retired_doc = load_json(args.retired, "retired list")
    validated = validate_retired(retired_doc, current_keys)

    existing = {}
    key = ""
    waba = ""
    if args.mode in ("dry_run", "apply"):
        key = os.environ.get("TELNYX_API_KEY", "")
        waba = os.environ.get("TELNYX_WABA_ID", "")
        if not key:
            fail("TELNYX_API_KEY is not configured in the production environment")
        if not waba:
            fail("TELNYX_WABA_ID is not configured in the production environment")
        existing = list_existing(key, waba)

    current = {(entry["name"], entry["language"]) for entry in validated}
    results, unresolved, counts = run_plan(validated, existing, args.mode, key, current)
    print_table(results, unresolved, counts, args.mode)

    if args.result:
        record = {
            "mode": args.mode,
            "retired": os.path.basename(args.retired),
            "total": len(validated),
            "counts": counts,
            "templates": results,
            "unlisted": unresolved,
        }
        with open(args.result, "w", encoding="utf-8") as handle:
            json.dump(record, handle, ensure_ascii=False, indent=2)
        print("RESULT %s" % args.result)

    if args.mode == "apply" and counts["refused"]:
        fail("%d template(s) were refused; see the result artifact for statuses" % counts["refused"])


if __name__ == "__main__":
    main()
