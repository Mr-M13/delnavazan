#!/usr/bin/env python3
"""Plan and (optionally) create Meta WhatsApp Cloud API templates.

This is the only code path that talks to the Meta WABA template API, and it is
deliberately narrow:

  - it validates the reviewed manifest before touching the network and fails
    closed on any structural error (provider/graph version/category/language/
    placeholder shape, duplicate names, missing samples);
  - it can only list templates (GET) and create missing templates (POST). There
    is no update, delete, send or deploy verb anywhere in this file;
  - it uses only META_ACCESS_TOKEN and META_WABA_ID, read from the environment
    and never echoed, so the token never appears in a command line or a log line;
  - it treats a 409 (duplicate) as a skip and never overwrites an existing
    template, and it refuses (without creating) on any other non-2xx response;
  - it writes a machine-readable per-template result so the run can be audited.

Modes:
  --validate-only  offline: validate the manifest and print the create/skip plan
                   assuming an empty WABA. No network, no credentials.
  --mode dry_run   list existing templates, then print and record what WOULD be
                   created. Creates nothing.
  --mode apply     list existing templates, then create only the missing ones
                   with ~2s pacing between creates.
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

GRAPH_BASE = "https://graph.facebook.com"
ALLOWED_LANGUAGES = ("fa", "en")
REQUIRED_PROVIDER = "meta_whatsapp_cloud"
REQUIRED_CATEGORY = "UTILITY"
ALLOWED_CATEGORIES = (REQUIRED_CATEGORY, "MARKETING")
VERSION_PATTERN = re.compile(r"^v[0-9]{1,3}\.[0-9]{1,2}$")
PAGE_SIZE = 200
CREATE_PACING_SECONDS = 2
BUTTON_LABEL_MAX = 25
MAX_BUTTONS = 3


def fail(message):
    sys.stderr.write("FAIL  %s\n" % message)
    sys.exit(1)


def load_manifest(path):
    try:
        with open(path, "r", encoding="utf-8") as handle:
            data = json.load(handle)
    except (OSError, ValueError) as exc:
        fail("cannot read manifest %s: %s" % (path, exc))
    if not isinstance(data, dict):
        fail("manifest root must be an object")
    return data


def validate_manifest(manifest):
    """Return the validated template list, failing closed on any error."""
    if manifest.get("provider") != REQUIRED_PROVIDER:
        fail("manifest provider must be %r" % REQUIRED_PROVIDER)
    version = manifest.get("graph_api_version")
    if not isinstance(version, str) or not VERSION_PATTERN.match(version):
        fail("manifest graph_api_version must look like v23.0")
    templates = manifest.get("templates")
    if not isinstance(templates, list) or not templates:
        fail("manifest must contain a non-empty 'templates' list")

    errors = []
    seen_names = set()
    validated = []
    for index, template in enumerate(templates):
        label = "template[%d]" % index

        provider = template.get("provider", REQUIRED_PROVIDER)
        if provider != REQUIRED_PROVIDER:
            errors.append("%s provider %r must be %r" % (label, provider, REQUIRED_PROVIDER))
            continue

        category = str(template.get("category", REQUIRED_CATEGORY)).upper()
        if category not in ALLOWED_CATEGORIES:
            errors.append("%s category %r must be one of %s" % (label, template.get("category"), ", ".join(ALLOWED_CATEGORIES)))
            continue

        name = template.get("name")
        if not isinstance(name, str) or not name:
            errors.append("%s is missing a name" % label)
            continue
        if re.fullmatch(r"[a-z0-9_]+", name) is None:
            errors.append("%s name %r must be lowercase letters, digits and underscores" % (label, name))
            continue
        language = template.get("language")
        identity = "%s|%s" % (name, language)
        if identity in seen_names:
            errors.append("%s duplicate name/language %r" % (label, identity))
            continue
        seen_names.add(identity)

        if language not in ALLOWED_LANGUAGES:
            errors.append("%s language %r must be one of %s" % (label, language, list(ALLOWED_LANGUAGES)))
            continue

        body = template.get("body")
        if not isinstance(body, str) or not body:
            errors.append("%s is missing a body" % label)
            continue

        variables = template.get("variable_order")
        if not isinstance(variables, list) or not variables:
            errors.append("%s 'variable_order' must be a non-empty list" % label)
            continue
        if len(set(variables)) != len(variables):
            errors.append("%s variables must be unique" % label)
            continue

        # Every {{...}} placeholder must be positional: no named {{var}} may
        # remain, and the body must use exactly the declared 1..n positions.
        named = []
        positional = []
        for token in re.findall(r"\{\{\s*([^{}]+?)\s*\}\}", body):
            if token.isdigit():
                positional.append(int(token))
            else:
                named.append(token)
        if named:
            errors.append("%s has named placeholders %r (only {{n}} is allowed)" % (label, named))
            continue
        if sorted(positional) != list(range(1, len(variables) + 1)):
            errors.append(
                "%s placeholders must use exactly %s"
                % (label, " ".join("{{%d}}" % number for number in range(1, len(variables) + 1)))
            )
            continue
        # Meta refuses a body that begins or ends with a parameter (error 2388299).
        if re.match(r"^\s*\{\{\d+\}\}", body) or re.search(r"\{\{\d+\}\}\s*$", body):
            errors.append("%s body must not begin or end with a parameter" % label)
            continue

        samples = template.get("samples")
        if not isinstance(samples, dict):
            errors.append("%s 'samples' must be an object" % label)
            continue
        missing_samples = [var for var in variables if var not in samples]
        if missing_samples:
            errors.append("%s variables %r have no sample" % (label, missing_samples))
            continue

        buttons = template.get("buttons", [])
        if not isinstance(buttons, list):
            errors.append("%s 'buttons' must be a list" % label)
            continue
        if len(buttons) > MAX_BUTTONS:
            errors.append("%s has %d buttons; at most %d are allowed" % (label, len(buttons), MAX_BUTTONS))
            continue
        button_error = validate_buttons(buttons, label)
        if button_error:
            errors.append(button_error)
            continue

        validated.append(template)

    if errors:
        for error in errors:
            sys.stderr.write("FAIL  %s\n" % error)
        fail("%d manifest validation error(s); nothing will be created" % len(errors))

    return validated


def validate_buttons(buttons, label):
    """Validate the static buttons Meta accepts in a reviewed template."""
    for index, button in enumerate(buttons):
        prefix = "%s button[%d]" % (label, index)
        if not isinstance(button, dict):
            return "%s must be an object" % prefix
        if button.get("type") == "QUICK_REPLY":
            text = button.get("text")
            if not isinstance(text, str) or not text.strip():
                return "%s is missing text" % prefix
            if len(text) > BUTTON_LABEL_MAX:
                return "%s text exceeds %d characters" % (prefix, BUTTON_LABEL_MAX)
            if "{{" in text or "}}" in text:
                return "%s text must not contain a placeholder" % prefix
            continue
        if button.get("type") != "URL":
            return "%s type must be URL or QUICK_REPLY" % prefix
        text = button.get("text")
        if not isinstance(text, str) or not text.strip():
            return "%s is missing text" % prefix
        if len(text) > BUTTON_LABEL_MAX:
            return "%s text exceeds %d characters" % (prefix, BUTTON_LABEL_MAX)
        url = button.get("url")
        if not isinstance(url, str) or not url.startswith("https://"):
            return "%s url must be an absolute https URL" % prefix
        if "{{" in url or "}}" in url:
            return "%s url must not contain a placeholder" % prefix
        if any(character.isspace() for character in url):
            return "%s url must not contain whitespace" % prefix
    return ""


def api_request(token, method, path, payload=None):
    """Issue one Meta Graph API request. Returns (status, parsed_json_or_none).

    The Authorization header is built from the environment token and is never
    returned, logged or printed.
    """
    url = GRAPH_BASE + path
    headers = {
        "Authorization": "Bearer " + token,
        "Accept": "application/json",
    }
    data = None
    if payload is not None:
        data = json.dumps(payload, ensure_ascii=False).encode("utf-8")
        headers["Content-Type"] = "application/json"
    request = urllib.request.Request(url, data=data, method=method, headers=headers)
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
        # request URL (which carries the WABA id) nor the token can be surfaced.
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
    error = body.get("error")
    if isinstance(error, dict):
        for key in ("code", "subcode", "type", "message"):
            value = error.get(key)
            if value is not None and str(value).strip() != "":
                parts.append(str(value).strip())
    for key in ("message", "detail", "title"):
        value = body.get(key)
        if isinstance(value, str) and value.strip():
            parts.append(value.strip())
    text = " · ".join(parts)
    return (" — " + text[:200]) if text else ""


def templates_path(version, waba_id):
    return "/%s/%s/message_templates" % (version, urllib.parse.quote(waba_id, safe=""))


def list_existing(token, version, waba_id):
    """Paginate every WABA template and return {(name, language): metadata}."""
    existing = {}
    after = None
    while True:
        query = {"fields": "name,status,language,category,id", "limit": PAGE_SIZE}
        if after:
            query["after"] = after
        status, body = api_request(token, "GET", templates_path(version, waba_id) + "?" + urllib.parse.urlencode(query))
        if status is None or status < 200 or status >= 300:
            fail("could not list existing templates (HTTP %s)" % ("unknown" if status is None else status))
        body = body or {}
        for item in body.get("data", []) or []:
            if not isinstance(item, dict):
                continue
            item_name = item.get("name")
            item_language = item.get("language")
            if item_name and item_language:
                existing[(item_name, item_language)] = {
                    "name": item_name,
                    "language": item_language,
                    "status": item.get("status"),
                    "category": item.get("category"),
                    "id": item.get("id"),
                }
        paging = body.get("paging") if isinstance(body.get("paging"), dict) else {}
        cursors = paging.get("cursors") if isinstance(paging.get("cursors"), dict) else {}
        next_after = cursors.get("after")
        if not next_after or next_after == after:
            break
        after = next_after
    return existing


def create_template(token, version, waba_id, template):
    """POST one missing template. Returns (result, status, detail)."""
    variables = template["variable_order"]
    samples = template["samples"]
    body_text = template["body"]
    if re.match(r"^\s*\{\{\d+\}\}", body_text) or re.search(r"\{\{\d+\}\}\s*$", body_text):
        return "refused", None, "leading_or_trailing_parameter"
    # Meta expects example.body_text as a list of example ROWS; one row carrying
    # one value per positional placeholder ([[v1, v2, ...]]).
    example_body_text = [[samples[var] for var in variables]]
    components = [
        {
            "type": "BODY",
            "text": body_text,
            "example": {"body_text": example_body_text},
        }
    ]
    if template.get("buttons"):
        components.append({"type": "BUTTONS", "buttons": template["buttons"]})
    payload = {
        "name": template["name"],
        "language": template["language"],
        "category": str(template.get("category", REQUIRED_CATEGORY)).upper(),
        "components": components,
    }
    status, body = api_request(token, "POST", templates_path(version, waba_id), payload)
    if status is None:
        return "refused", None, "transport error"
    if 200 <= status < 300:
        return "created", status, "ok"
    if status == 409:
        return "skipped", status, "duplicate"
    return "refused", status, "status %s%s" % (status, _provider_error_detail(body))


def reviewed_keys(templates):
    return {(template["name"], template["language"]) for template in templates}


def unlisted_templates(existing, reviewed):
    """Return Delnavazan-prefixed WABA templates outside the reviewed manifest."""
    unlisted = []
    for key, item in existing.items():
        name = str(item.get("name") or "")
        if key in reviewed:
            continue
        if not (name.startswith("dzn_") or name.startswith("delnavazan_")):
            continue
        unlisted.append(item)
    return sorted(unlisted, key=lambda item: (str(item.get("name")), str(item.get("language"))))


def run_plan(validated, existing, mode, token, version, waba_id):
    """Return the per-template results and summary counts."""
    results = []
    counts = {"create": 0, "skip": 0, "created": 0, "refused": 0, "category_mismatch": 0}
    for template in validated:
        key = (template["name"], template["language"])
        if key in existing:
            provider = existing[key]
            provider_category = str(provider.get("category") or "").upper()
            reviewed_category = str(template.get("category", REQUIRED_CATEGORY)).upper()
            category_match = provider_category == reviewed_category
            results.append({
                "name": template["name"],
                "language": template["language"],
                "result": "skip",
                "status": None,
                "detail": "already exists",
                "provider_status": provider.get("status"),
                "provider_category": provider_category,
                "reviewed_category": reviewed_category,
                "category_match": category_match,
            })
            counts["skip"] += 1
            if not category_match:
                counts["category_mismatch"] += 1
            continue
        if mode == "apply":
            result, status, detail = create_template(token, version, waba_id, template)
            results.append({"name": template["name"], "language": template["language"], "result": result, "status": status, "detail": detail})
            if result == "created":
                counts["created"] += 1
            elif result == "skipped":
                counts["skip"] += 1
            else:
                counts["refused"] += 1
            time.sleep(CREATE_PACING_SECONDS)
        else:
            results.append({"name": template["name"], "language": template["language"], "result": "create", "status": None, "detail": "would create"})
            counts["create"] += 1
    return results, counts, unlisted_templates(existing, reviewed_keys(validated))


def print_table(results, counts, unlisted, mode):
    print("MODE   %s" % mode)
    print("TOTAL  %d" % len(results))
    for key in ("create", "created", "skip", "refused", "category_mismatch"):
        if counts.get(key):
            print("%-17s %d" % (key.upper(), counts[key]))
    print("UNLISTED          %d" % len(unlisted))
    for row in results:
        status = row["status"] if row["status"] is not None else "-"
        provider_category = row.get("provider_category") or "-"
        print("%-7s %-60s %s %s" % (row["result"].upper(), row["name"], row["language"] + " " + str(status), provider_category))
    for row in unlisted:
        print("UNLISTED %-52s %s %s %s" % (row["name"], row["language"], row.get("status"), row.get("category")))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--manifest", required=True, help="path to meta-whatsapp-templates.json")
    parser.add_argument("--mode", choices=("validate-only", "dry_run", "apply"), default="validate-only")
    parser.add_argument("--result", default=None, help="write a JSON result file for the job artifact")
    args = parser.parse_args()

    manifest = load_manifest(args.manifest)
    validated = validate_manifest(manifest)
    version = manifest["graph_api_version"]

    existing = {}
    token = ""
    waba = ""
    if args.mode in ("dry_run", "apply"):
        token = os.environ.get("META_ACCESS_TOKEN", "")
        waba = os.environ.get("META_WABA_ID", "")
        if not token:
            fail("META_ACCESS_TOKEN is not configured in the production environment")
        if not waba:
            fail("META_WABA_ID is not configured in the production environment")
        existing = list_existing(token, version, waba)

    results, counts, unlisted = run_plan(validated, existing, args.mode, token, version, waba)
    print_table(results, counts, unlisted, args.mode)

    if args.result:
        record = {
            "mode": args.mode,
            "manifest": os.path.basename(args.manifest),
            "total": len(validated),
            "counts": counts,
            "templates": results,
            "unlisted": unlisted,
        }
        with open(args.result, "w", encoding="utf-8") as handle:
            json.dump(record, handle, ensure_ascii=False, indent=2)
        print("RESULT %s" % args.result)

    if args.mode == "apply" and counts["refused"]:
        fail("%d template(s) were refused; see the result artifact for statuses" % counts["refused"])


if __name__ == "__main__":
    main()
