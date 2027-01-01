#!/usr/bin/env python3
"""Capture non-mutating runner connectivity evidence for protected production workflows.

The snapshot is deliberately bounded and sanitized: it records public egress address
discovery (through trusted HTTPS echo endpoints), target DNS resolution, and at most one
non-authenticated TCP/22 SSH banner probe. It never invokes SSH authentication, reads
secrets, or mutates the target. Discovery and probe failures are recorded as closed
outcomes and the script still exits zero so observability cannot block an authorised
production operation.
"""
from __future__ import annotations

import argparse
import datetime as _dt
import errno
import ipaddress
import json
import os
import pathlib
import re
import shutil
import socket
import subprocess
import sys
import threading
import time

SCHEMA_VERSION = "runner_connectivity_evidence_v1"
DEFAULT_HOST = "cp119.hosting-cloud.net"
DEFAULT_PORT = 22
DNS_TIMEOUT_SECONDS = 5.0
CONNECT_TIMEOUT_SECONDS = 5.0
BANNER_TIMEOUT_SECONDS = 2.0
IP_ENDPOINTS = {
    4: ("api.ipify.org", "https://api.ipify.org"),
    6: ("api64.ipify.org-ipv6", "https://api64.ipify.org"),
}


def utc_now() -> str:
    return _dt.datetime.now(_dt.timezone.utc).isoformat(timespec="milliseconds").replace("+00:00", "Z")


def clean_env(name: str, limit: int = 160) -> str:
    value = str(os.environ.get(name, ""))
    value = re.sub(r"[\x00-\x1f\x7f]+", "", value).strip()
    return value[:limit]


def safe_run_id(value: str) -> str:
    return value if re.fullmatch(r"[0-9]{1,24}", value) else ""


def safe_sha(value: str) -> str:
    return value.lower() if re.fullmatch(r"[0-9a-fA-F]{40}", value) else ""


def discover_ip(family: int) -> dict:
    if shutil.which("curl") is None:
        return {"available": False, "address": None, "source": None, "error": "curl_unavailable"}
    label, url = IP_ENDPOINTS[family]
    try:
        completed = subprocess.run(
            [
                "curl",
                f"-{family}",
                "--noproxy",
                "*",
                "--proto",
                "=https",
                "--tlsv1.2",
                "-fsS",
                "--connect-timeout",
                "3",
                "--max-time",
                "5",
                url,
            ],
            capture_output=True,
            text=True,
            timeout=7,
            check=False,
        )
    except subprocess.TimeoutExpired:
        return {"available": False, "address": None, "source": label, "error": "discovery_timeout"}
    except OSError:
        return {"available": False, "address": None, "source": label, "error": "curl_unavailable"}
    if completed.returncode != 0:
        return {"available": False, "address": None, "source": label, "error": "discovery_request_failed"}
    raw = (completed.stdout or "").strip()
    if raw == "" or len(raw) > 64 or any(ch.isspace() for ch in raw):
        return {"available": False, "address": None, "source": label, "error": "invalid_ip_response"}
    try:
        parsed = ipaddress.ip_address(raw)
    except ValueError:
        return {"available": False, "address": None, "source": label, "error": "invalid_ip_response"}
    if parsed.version != family:
        return {"available": False, "address": None, "source": label, "error": "ip_family_mismatch"}
    return {"available": True, "address": str(parsed), "source": label, "error": None}


def resolve_target(host: str, port: int) -> dict:
    started = time.monotonic()
    box: dict = {}

    def worker() -> None:
        try:
            box["infos"] = socket.getaddrinfo(host, port, type=socket.SOCK_STREAM)
        except socket.gaierror:
            box["error"] = "dns_resolution_failed"
        except OSError:
            box["error"] = "dns_resolution_error"

    thread = threading.Thread(target=worker, daemon=True)
    thread.start()
    thread.join(DNS_TIMEOUT_SECONDS)
    if thread.is_alive():
        return {
            "status": "failed",
            "error": "dns_resolution_timeout",
            "duration_ms": int((time.monotonic() - started) * 1000),
            "addresses": [],
        }
    if "error" in box:
        return {
            "status": "failed",
            "error": str(box["error"]),
            "duration_ms": int((time.monotonic() - started) * 1000),
            "addresses": [],
        }
    seen = set()
    addresses = []
    for family, _socktype, _proto, _canon, sockaddr in box.get("infos", []):
        if family not in (socket.AF_INET, socket.AF_INET6):
            continue
        address = sockaddr[0]
        try:
            parsed = ipaddress.ip_address(str(address))
        except ValueError:
            continue
        key = (parsed.version, str(parsed))
        if key in seen:
            continue
        seen.add(key)
        addresses.append({"family": f"IPv{parsed.version}", "address": str(parsed)})
    addresses.sort(key=lambda row: (row["family"], row["address"]))
    return {
        "status": "ok" if addresses else "failed",
        "error": None if addresses else "dns_no_stream_address",
        "duration_ms": int((time.monotonic() - started) * 1000),
        "addresses": addresses,
    }


def probe_target(host: str, port: int, dns: dict, connect_timeout: float = CONNECT_TIMEOUT_SECONDS, banner_timeout: float = BANNER_TIMEOUT_SECONDS) -> dict:
    del host  # The probe uses the already-bounded DNS result; no second unbounded lookup.
    started_utc = utc_now()
    started = time.monotonic()
    result = {
        "started_at_utc": started_utc,
        "finished_at_utc": started_utc,
        "duration_ms": 0,
        "outcome": "unexpected_error",
        "transport_class": "ambiguous_transport_failure",
        "banner_prefix": "not_read",
        "peer_address": None,
        "peer_family": None,
    }
    sock = None
    try:
        addresses = dns.get("addresses", []) if isinstance(dns, dict) and dns.get("status") == "ok" else []
        if not addresses:
            result["outcome"] = "dns_failure"
            result["transport_class"] = "confirmed_pre_connect"
            return result
        deadline = started + connect_timeout
        last_outcome = "connect_timeout"
        last_class = "confirmed_pre_connect"
        for row in addresses:
            remaining = deadline - time.monotonic()
            if remaining <= 0:
                last_outcome = "connect_timeout"
                last_class = "confirmed_pre_connect"
                break
            family = socket.AF_INET if row.get("family") == "IPv4" else socket.AF_INET6
            address = str(row.get("address", ""))
            candidate = socket.socket(family, socket.SOCK_STREAM)
            candidate.settimeout(remaining)
            try:
                candidate.connect((address, port))
            except (socket.timeout, TimeoutError):
                try:
                    candidate.close()
                except OSError:
                    pass
                last_outcome = "connect_timeout"
                last_class = "confirmed_pre_connect"
                break
            except ConnectionRefusedError:
                try:
                    candidate.close()
                except OSError:
                    pass
                last_outcome = "connect_refused"
                last_class = "confirmed_pre_connect"
                continue
            except OSError as error:
                try:
                    candidate.close()
                except OSError:
                    pass
                code = error.errno
                if code == errno.ETIMEDOUT:
                    last_outcome = "connect_timeout"
                    last_class = "confirmed_pre_connect"
                    break
                if code == errno.ECONNREFUSED:
                    last_outcome = "connect_refused"
                elif code in (errno.ENETUNREACH, errno.EHOSTUNREACH):
                    last_outcome = "network_unreachable"
                else:
                    last_outcome = "connect_error"
                last_class = "confirmed_pre_connect"
                continue
            sock = candidate
            try:
                peer = sock.getpeername()
                peer_ip = ipaddress.ip_address(str(peer[0]))
                result["peer_address"] = str(peer_ip)
                result["peer_family"] = f"IPv{peer_ip.version}"
            except (OSError, ValueError, IndexError):
                result["peer_address"] = address if re.fullmatch(r"[0-9a-fA-F:.]+", address) else None
                result["peer_family"] = str(row.get("family") or "") or None
            break
        if sock is None:
            result["outcome"] = last_outcome
            result["transport_class"] = last_class
            return result
        sock.settimeout(banner_timeout)
        try:
            banner = sock.recv(255)
        except (socket.timeout, TimeoutError):
            result["outcome"] = "handshake_timeout"
            result["transport_class"] = "ambiguous_transport_failure"
            return result
        except OSError:
            result["outcome"] = "handshake_reset"
            result["transport_class"] = "ambiguous_transport_failure"
            return result
        if not banner:
            result["outcome"] = "connection_closed_before_banner"
            result["transport_class"] = "ambiguous_transport_failure"
            result["banner_prefix"] = "none"
            return result
        if banner.startswith(b"SSH-2.0-"):
            result["outcome"] = "ok_ssh2_banner"
            result["transport_class"] = "ok"
            result["banner_prefix"] = "ssh2"
        elif banner.startswith(b"SSH-"):
            result["outcome"] = "ok_ssh_banner"
            result["transport_class"] = "ok"
            result["banner_prefix"] = "ssh_other"
        else:
            result["outcome"] = "unexpected_banner"
            result["transport_class"] = "ambiguous_transport_failure"
            result["banner_prefix"] = "non_ssh"
        return result
    except Exception:
        result["outcome"] = "unexpected_error"
        result["transport_class"] = "ambiguous_transport_failure"
        return result
    finally:
        if sock is not None:
            try:
                sock.close()
            except OSError:
                pass
        result["finished_at_utc"] = utc_now()
        result["duration_ms"] = int((time.monotonic() - started) * 1000)


def build_evidence(host: str, port: int) -> dict:
    started_utc = utc_now()
    ipv4 = discover_ip(4)
    ipv6 = discover_ip(6)
    dns = resolve_target(host, port)
    probe = probe_target(host, port, dns)
    proxy_present = any(
        os.environ.get(name, "") != ""
        for name in ("HTTPS_PROXY", "https_proxy", "HTTP_PROXY", "http_proxy", "ALL_PROXY", "all_proxy")
    )
    return {
        "schema": SCHEMA_VERSION,
        "captured_at_utc": started_utc,
        "finished_at_utc": utc_now(),
        "workflow": clean_env("GITHUB_WORKFLOW"),
        "workflow_ref": clean_env("GITHUB_WORKFLOW_REF", 240),
        "job": clean_env("GITHUB_JOB"),
        "run_id": safe_run_id(clean_env("GITHUB_RUN_ID")),
        "run_attempt": safe_run_id(clean_env("GITHUB_RUN_ATTEMPT")),
        "event": clean_env("GITHUB_EVENT_NAME"),
        "sha": safe_sha(clean_env("GITHUB_SHA")),
        "runner_os": clean_env("RUNNER_OS"),
        "target_host": host,
        "target_port": port,
        "proxy_environment_present": proxy_present,
        "public_ip": {"ipv4": ipv4, "ipv6": ipv6},
        "dns": dns,
        "probe": probe,
        "limitations": [
            "public_ip uses an HTTPS echo service; proxy/NAT paths can differ from SSH egress",
            "probe is one separate non-authenticated TCP/22 connection and does not prove workflow SSH authentication/outcome",
            "historical GitHub Actions runs do not retain runner public egress IP addresses",
        ],
    }


def write_output(payload: dict, output: str) -> None:
    if not output:
        return
    try:
        target = pathlib.Path(output)
        target.parent.mkdir(parents=True, exist_ok=True)
        temp = target.with_name(target.name + f".tmp.{os.getpid()}")
        temp.write_text(json.dumps(payload, sort_keys=True, separators=(",", ":"), ensure_ascii=True) + "\n", encoding="utf-8")
        os.replace(temp, target)
    except Exception:
        try:
            if "temp" in locals() and temp.exists():
                temp.unlink()
        except Exception:
            pass


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description="Capture non-mutating runner connectivity evidence.")
    parser.add_argument("--host", default=DEFAULT_HOST)
    parser.add_argument("--port", type=int, default=DEFAULT_PORT)
    parser.add_argument(
        "--output",
        default=str(pathlib.Path(os.environ.get("RUNNER_TEMP", "")) / "runner-connectivity-evidence.json") if os.environ.get("RUNNER_TEMP") else "",
    )
    args = parser.parse_args(argv)
    host = args.host.strip().lower()
    if not re.fullmatch(r"[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?", host):
        host = DEFAULT_HOST
    port = args.port if 1 <= args.port <= 65535 else DEFAULT_PORT
    try:
        payload = build_evidence(host, port)
    except Exception:
        payload = {
            "schema": SCHEMA_VERSION,
            "captured_at_utc": utc_now(),
            "finished_at_utc": utc_now(),
            "target_host": host,
            "target_port": port,
            "error": "evidence_collection_internal_error",
        }
    write_output(payload, args.output)
    print("RUNNER_CONNECTIVITY_EVIDENCE=" + json.dumps(payload, sort_keys=True, separators=(",", ":"), ensure_ascii=True))
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main(sys.argv[1:]))
    except SystemExit:
        raise
    except Exception:
        # Never block an authorised production operation on observability failure.
        raise SystemExit(0)
