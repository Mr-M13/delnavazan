#!/usr/bin/env bash
# Provision the restricted Pi archive account and dedicated archive root, install the
# repository forced-command helper, and write/validate its authorized_keys entry.
# Run only on the Pi with an already-verified mounted filesystem.
set -Eeuo pipefail

mbox_script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"

pi_archive_usage() {
  echo "usage: mbox-provision.sh [--render-forced-command | --validate-authorized-keys <file>]" >&2
}

pi_archive_require_safe_path() {
  local label="$1" value="$2"
  case "$value" in
    /*) ;;
    *) echo "error: $label must be an absolute path: $value" >&2; return 1;;
  esac
  if [[ -z "$value" || "$value" == "/" || "$value" == *[!A-Za-z0-9._/-]* || "$value" == *".."* || "$value" == *"//"* ]]; then
    echo "error: $label must be a normalized absolute path without unsupported characters: $value" >&2
    return 1
  fi
}

pi_archive_validate_public_key() {
  local key="$1" type token rest
  if [[ -z "$key" || "$key" == *$'\n'* || "$key" == *$'\r'* ]]; then
    echo 'error: archive public key must be one non-empty line' >&2
    return 1
  fi
  type="${key%% *}"
  if [[ "$type" == "$key" ]]; then
    echo 'error: archive public key is missing key material' >&2
    return 1
  fi
  rest="${key#* }"
  token="${rest%% *}"
  case "$type" in
    ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp256|ecdsa-sha2-nistp384|ecdsa-sha2-nistp521|sk-ssh-ed25519@openssh.com|sk-ecdsa-sha2-nistp256@openssh.com) ;;
    *) echo "error: unsupported archive public key type: $type" >&2; return 1;;
  esac
  case "$token" in
    ''|*[!A-Za-z0-9+/=]*) echo 'error: archive public key material is invalid' >&2; return 1;;
  esac
}

pi_archive_resolve_config() {
  archive_account="${DZN_ARCHIVE_ACCOUNT:-delnavazan-archive}"
  archive_root="${DZN_ARCHIVE_ROOT:-/mnt/mbox/DelnavazanRecordings}"
  archive_marker="${DZN_ARCHIVE_MOUNT_MARKER:-/mnt/mbox/.delnavazan-mount}"
  archive_key_file="${DZN_ARCHIVE_AUTHORIZED_KEYS:-/home/${archive_account}/.ssh/authorized_keys}"
  archive_helper_path="${DZN_ARCHIVE_HELPER_PATH:-/usr/local/lib/delnavazan/pi-archive-shell.py}"
  archive_python="${DZN_ARCHIVE_PYTHON:-$(command -v python3 2>/dev/null || true)}"
  archive_log_path="${DZN_ARCHIVE_LOG:-/home/${archive_account}/.dzn-archive-shell.log}"
}

pi_archive_forced_command() {
  local root="$1" marker="$2" helper="$3" python="$4" log="$5"
  pi_archive_require_safe_path 'archive root' "$root" || return 1
  pi_archive_require_safe_path 'mount marker' "$marker" || return 1
  pi_archive_require_safe_path 'helper path' "$helper" || return 1
  pi_archive_require_safe_path 'python path' "$python" || return 1
  pi_archive_require_safe_path 'log path' "$log" || return 1
  printf 'DZN_ARCHIVE_ROOT=%s DZN_ARCHIVE_MARKER=%s DZN_ARCHIVE_LOG=%s %s %s' "$root" "$marker" "$log" "$python" "$helper"
}

pi_archive_authorized_key_line() {
  local forced="$1" public_key="$2"
  printf 'command="%s",restrict %s dzn-archive-managed' "$forced" "$public_key"
}

pi_archive_validate_authorized_keys() {
  local file="$1" forced="$2" managed=0 line remainder key prefix
  [[ -f "$file" && ! -L "$file" ]] || { echo "error: authorized_keys is not a regular file: $file" >&2; return 1; }
  [[ -n "$(find "$file" -maxdepth 0 -perm 0600 -print 2>/dev/null || true)" ]] || { echo "error: authorized_keys must have mode 0600: $file" >&2; return 1; }
  prefix="command=\"$forced\",restrict "
  while IFS= read -r line || [[ -n "$line" ]]; do
    [[ -z "$line" ]] && continue
    case "$line" in
      *"/usr/bin/rrsync"*) echo 'error: authorized_keys still contains the retired rrsync forced command' >&2; return 1;;
    esac
    case "$line" in
      "$prefix"*" dzn-archive-managed")
        managed=$((managed + 1))
        remainder="${line#"$prefix"}"
        key="${remainder% dzn-archive-managed}"
        pi_archive_validate_public_key "$key" || return 1
        ;;
      *" dzn-archive-managed")
        echo 'error: authorized_keys managed archive line has a mismatched forced command' >&2
        return 1
        ;;
    esac
  done < "$file"
  [[ "$managed" -eq 1 ]] || { echo 'error: authorized_keys must contain exactly one managed archive key' >&2; return 1; }
}

pi_archive_write_authorized_key() {
  local key_file="$1" public_key="$2" forced="$3" line tmp
  pi_archive_require_safe_path 'authorized_keys path' "$key_file" || return 1
  pi_archive_validate_public_key "$public_key" || return 1
  mkdir -p "$(dirname "$key_file")"
  tmp="$(mktemp "${key_file}.tmp.XXXXXX")" || { echo 'error: cannot create temporary authorized_keys file' >&2; return 1; }
  chmod 0600 "$tmp"
  if [[ -f "$key_file" ]]; then
    while IFS= read -r line || [[ -n "$line" ]]; do
      case "$line" in
        *"/usr/bin/rrsync"*|*"dzn-archive-managed"*) continue;;
      esac
      printf '%s\n' "$line" >> "$tmp"
    done < "$key_file"
  fi
  printf '%s\n' "$(pi_archive_authorized_key_line "$forced" "$public_key")" >> "$tmp"
  chmod 0600 "$tmp"
  if ! pi_archive_validate_authorized_keys "$tmp" "$forced"; then
    rm -f "$tmp"
    return 1
  fi
  mv "$tmp" "$key_file"
  chmod 0600 "$key_file"
}

pi_archive_provision_main() {
  local account root marker key_file helper_path python_bin log_path mount_source mount_target root_device mbox_device
  local fs_uuid pub forced helper_source state
  [[ $# -eq 0 ]] || { pi_archive_usage; return 2; }
  [[ $EUID -eq 0 ]] || { echo 'error: run as root on the Pi' >&2; return 1; }
  pi_archive_resolve_config
  account="$archive_account"; root="$archive_root"; marker="$archive_marker"; key_file="$archive_key_file"
  helper_path="$archive_helper_path"; python_bin="$archive_python"; log_path="$archive_log_path"
  pi_archive_require_safe_path 'archive root' "$root" || return 1
  pi_archive_require_safe_path 'mount marker' "$marker" || return 1
  pi_archive_require_safe_path 'helper path' "$helper_path" || return 1
  pi_archive_require_safe_path 'authorized_keys path' "$key_file" || return 1
  pi_archive_require_safe_path 'log path' "$log_path" || return 1
  pi_archive_require_safe_path 'python path' "$python_bin" || return 1
  case "$root" in /mnt/mbox/*) ;; *) echo 'error: archive root must be under /mnt/mbox' >&2; return 1;; esac
  case "$marker" in /mnt/mbox/*) ;; *) echo 'error: mount marker must be under /mnt/mbox' >&2; return 1;; esac
  case "$helper_path" in /usr/local/*) ;; *) echo 'error: helper path must be under /usr/local' >&2; return 1;; esac
  case "$log_path" in "/home/${account}/"*) ;; *) echo "error: log path must stay under /home/${account}" >&2; return 1;; esac
  [[ -x "$python_bin" ]] || { echo "error: python3 is unavailable: $python_bin" >&2; return 1; }
  [[ -d /mnt/mbox ]] || { echo 'error: /mnt/mbox is absent; refusing to create it on the root filesystem' >&2; return 1; }
  mount_source="$(findmnt -n -o SOURCE -T /mnt/mbox || true)"
  mount_target="$(findmnt -n -o TARGET -T /mnt/mbox || true)"
  root_device="$(stat -c %d / 2>/dev/null || true)"
  mbox_device="$(stat -c %d /mnt/mbox 2>/dev/null || true)"
  [[ -n "$mount_source" && -n "$mount_target" ]] || { echo 'error: /mnt/mbox is not a mounted filesystem' >&2; return 1; }
  [[ "$mount_target" != "/" ]] || { echo 'error: /mnt/mbox resolves to the Pi root filesystem' >&2; return 1; }
  [[ "$root_device" != "$mbox_device" ]] || { echo 'error: /mnt/mbox is on the root filesystem' >&2; return 1; }

  getent group "$account" >/dev/null || groupadd --system "$account"
  id "$account" >/dev/null 2>&1 || useradd --system --gid "$account" --home-dir "/home/${account}" --shell /bin/bash --create-home "$account"
  install -d -m 0700 -o "$account" -g "$account" "$root"
  install -d -m 0700 -o "$account" -g "$account" "/home/${account}/.ssh"
  install -d -m 0700 -o "$account" -g "$account" "$(dirname "$log_path")"

  findmnt -n -o SOURCE -T /mnt/mbox > "$marker.tmp"
  printf '\n%s\n' "$(hostname -f 2>/dev/null || hostname)" >> "$marker.tmp"
  fs_uuid="$(findmnt -n -o UUID -T /mnt/mbox || true)"
  if [[ -n "$fs_uuid" ]]; then printf '%s\n' "$fs_uuid" >> "$marker.tmp"; fi
  chown "$account:$account" "$marker.tmp" && chmod 0600 "$marker.tmp" && mv "$marker.tmp" "$marker"

  helper_source="${mbox_script_dir}/pi-archive-shell.py"
  [[ -f "$helper_source" && ! -L "$helper_source" ]] || { echo "error: helper source is missing: $helper_source" >&2; return 1; }
  install -d -m 0755 -o root -g root "$(dirname "$helper_path")"
  install -m 0755 -o root -g root "$helper_source" "$helper_path"
  state="$(stat -c '%u:%a' "$helper_path")"
  [[ "$state" == "0:755" ]] || { echo "error: installed helper must be root-owned mode 0755: $helper_path" >&2; return 1; }

  if [[ ! -e "$log_path" ]]; then install -m 0600 -o "$account" -g "$account" /dev/null "$log_path"; else chown "$account:$account" "$log_path"; chmod 0600 "$log_path"; fi
  [[ -f "$log_path" && ! -L "$log_path" ]] || { echo "error: archive log path is not a regular file: $log_path" >&2; return 1; }

  forced="$(pi_archive_forced_command "$root" "$marker" "$helper_path" "$python_bin" "$log_path")"
  pub=""
  if [[ -n "${DZN_ARCHIVE_SSH_PUBLIC_KEY:-}" ]]; then
    pub="$DZN_ARCHIVE_SSH_PUBLIC_KEY"
  elif [[ -s "${key_file}.pub" ]]; then
    pub="$(head -n 1 "${key_file}.pub")"
  else
    echo "error: provide the archive public key in ${key_file}.pub or DZN_ARCHIVE_SSH_PUBLIC_KEY" >&2
    return 1
  fi
  pi_archive_write_authorized_key "$key_file" "$pub" "$forced"
  chown "$account:$account" "$key_file"
  chmod 0600 "$key_file"
  pi_archive_validate_authorized_keys "$key_file" "$forced"
  [[ "$(stat -c '%U:%a' "$key_file")" == "${account}:600" ]] || { echo "error: authorized_keys ownership/mode is invalid: $key_file" >&2; return 1; }

  # Playback sees the same mount read-only through a separate sshfs identity/key managed by infra.
  install -d -m 0700 -o "$account" -g "$account" /var/lib/delnavazan-archive-playback 2>/dev/null || true
  echo "archive root ready: $root (source=$mount_source target=$mount_target marker=$marker helper=$helper_path)"
}

pi_archive_cli() {
  local key_file forced
  case "${1:-}" in
    "")
      pi_archive_provision_main
      ;;
    --render-forced-command)
      shift
      [[ $# -eq 0 ]] || { pi_archive_usage; return 2; }
      pi_archive_resolve_config
      pi_archive_forced_command "$archive_root" "$archive_marker" "$archive_helper_path" "$archive_python" "$archive_log_path"
      printf '\n'
      ;;
    --validate-authorized-keys)
      shift
      [[ $# -eq 1 ]] || { pi_archive_usage; return 2; }
      key_file="$1"
      pi_archive_resolve_config
      forced="$(pi_archive_forced_command "$archive_root" "$archive_marker" "$archive_helper_path" "$archive_python" "$archive_log_path")"
      pi_archive_validate_authorized_keys "$key_file" "$forced"
      echo 'authorized_keys validation passed'
      ;;
    *)
      pi_archive_usage
      return 2
      ;;
  esac
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  pi_archive_cli "$@"
fi
