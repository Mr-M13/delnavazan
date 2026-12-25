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
  archive_rsync_binary="${DZN_ARCHIVE_RSYNC_BINARY:-/usr/bin/rsync}"
  archive_log_path="${DZN_ARCHIVE_LOG:-/home/${archive_account}/.dzn-archive-shell.log}"
}

pi_archive_provision_python() {
  local python="${archive_python:-${DZN_ARCHIVE_PYTHON:-$(command -v python3 2>/dev/null || true)}}"
  pi_archive_require_safe_path 'python path' "$python" || return 1
  [[ -x "$python" ]] || { echo "error: python3 is unavailable: $python" >&2; return 1; }
  printf '%s' "$python"
}

pi_archive_run_helper() {
  local python
  python="$(pi_archive_provision_python)" || return 1
  "$python" "${mbox_script_dir}/pi-archive-provision.py" "$@"
}

pi_archive_forced_command() {
  local root="$1" marker="$2" rsync="$3" helper="$4" python="$5" log="$6"
  pi_archive_require_safe_path 'archive root' "$root" || return 1
  pi_archive_require_safe_path 'mount marker' "$marker" || return 1
  pi_archive_require_safe_path 'rsync binary' "$rsync" || return 1
  pi_archive_require_safe_path 'helper path' "$helper" || return 1
  pi_archive_require_safe_path 'python path' "$python" || return 1
  pi_archive_require_safe_path 'log path' "$log" || return 1
  printf 'DZN_ARCHIVE_ROOT=%s DZN_ARCHIVE_MARKER=%s DZN_ARCHIVE_RSYNC_BINARY=%s DZN_ARCHIVE_LOG=%s %s %s' "$root" "$marker" "$rsync" "$log" "$python" "$helper"
}

pi_archive_authorized_key_line() {
  local forced="$1" public_key="$2"
  printf 'command="%s",restrict %s dzn-archive-managed' "$forced" "$public_key"
}

pi_archive_ensure_dir() {
  local path="$1" owner="${2:--}" mode="${3:-0700}"
  pi_archive_require_safe_path 'directory path' "$path" || return 1
  pi_archive_run_helper ensure-dir "$path" "$owner" "$mode"
}

pi_archive_ensure_log_file() {
  local path="$1" owner="${2:--}"
  pi_archive_require_safe_path 'log path' "$path" || return 1
  pi_archive_run_helper ensure-log "$path" "$owner"
}

pi_archive_read_public_key() {
  local path="$1"
  pi_archive_require_safe_path 'public key path' "$path" || return 1
  pi_archive_run_helper read-pubkey "$path"
}

pi_archive_write_marker() {
  local path="$1" owner="${2:--}"
  pi_archive_require_safe_path 'mount marker path' "$path" || return 1
  pi_archive_run_helper write-marker "$path" "$owner"
}

pi_archive_validate_authorized_keys() {
  local file="$1" forced="$2" owner="${3:--}"
  pi_archive_require_safe_path 'authorized_keys path' "$file" || return 1
  [[ -n "$forced" ]] || { echo 'error: forced command is required' >&2; return 1; }
  pi_archive_run_helper validate-authorized-keys "$file" "$forced" "$owner"
}

pi_archive_write_authorized_key() {
  local key_file="$1" public_key="$2" forced="$3" owner="${4:--}"
  pi_archive_require_safe_path 'authorized_keys path' "$key_file" || return 1
  pi_archive_validate_public_key "$public_key" || return 1
  [[ -n "$forced" ]] || { echo 'error: forced command is required' >&2; return 1; }
  pi_archive_run_helper write-authorized-key "$key_file" "$public_key" "$forced" "$owner"
}

pi_archive_provision_main() {
  local account root marker key_file helper_path python_bin log_path rsync_binary
  local mount_source mount_target root_device mbox_device fs_uuid pub forced helper_source state
  [[ $# -eq 0 ]] || { pi_archive_usage; return 2; }
  [[ $EUID -eq 0 ]] || { echo 'error: run as root on the Pi' >&2; return 1; }
  pi_archive_resolve_config
  account="$archive_account"; root="$archive_root"; marker="$archive_marker"; key_file="$archive_key_file"
  helper_path="$archive_helper_path"; python_bin="$archive_python"; log_path="$archive_log_path"; rsync_binary="$archive_rsync_binary"
  pi_archive_require_safe_path 'archive root' "$root" || return 1
  pi_archive_require_safe_path 'mount marker' "$marker" || return 1
  pi_archive_require_safe_path 'helper path' "$helper_path" || return 1
  pi_archive_require_safe_path 'authorized_keys path' "$key_file" || return 1
  pi_archive_require_safe_path 'log path' "$log_path" || return 1
  pi_archive_require_safe_path 'python path' "$python_bin" || return 1
  pi_archive_require_safe_path 'rsync binary' "$rsync_binary" || return 1
  case "$root" in /mnt/mbox/*) ;; *) echo 'error: archive root must be under /mnt/mbox' >&2; return 1;; esac
  case "$marker" in /mnt/mbox/*) ;; *) echo 'error: mount marker must be under /mnt/mbox' >&2; return 1;; esac
  case "$helper_path" in /usr/local/*) ;; *) echo 'error: helper path must be under /usr/local' >&2; return 1;; esac
  case "$log_path" in "/home/${account}/"*) ;; *) echo "error: log path must stay under /home/${account}" >&2; return 1;; esac
  [[ -x "$python_bin" ]] || { echo "error: python3 is unavailable: $python_bin" >&2; return 1; }
  [[ -x "$rsync_binary" ]] || { echo "error: rsync is unavailable: $rsync_binary" >&2; return 1; }
  [[ -d /mnt/mbox && ! -L /mnt/mbox ]] || { echo 'error: /mnt/mbox is absent or a symlink; refusing to create it on the root filesystem' >&2; return 1; }
  mount_source="$(findmnt -n -o SOURCE -T /mnt/mbox || true)"
  mount_target="$(findmnt -n -o TARGET -T /mnt/mbox || true)"
  root_device="$(stat -c %d / 2>/dev/null || true)"
  mbox_device="$(stat -c %d /mnt/mbox 2>/dev/null || true)"
  [[ -n "$mount_source" && -n "$mount_target" ]] || { echo 'error: /mnt/mbox is not a mounted filesystem' >&2; return 1; }
  [[ "$mount_target" != "/" ]] || { echo 'error: /mnt/mbox resolves to the Pi root filesystem' >&2; return 1; }
  [[ "$root_device" != "$mbox_device" ]] || { echo 'error: /mnt/mbox is on the root filesystem' >&2; return 1; }

  getent group "$account" >/dev/null || groupadd --system "$account"
  id "$account" >/dev/null 2>&1 || useradd --system --gid "$account" --home-dir "/home/${account}" --shell /bin/bash --create-home "$account"
  pi_archive_ensure_dir "/home/${account}" "$account" 0700
  pi_archive_ensure_dir "/home/${account}/.ssh" "$account" 0700
  pi_archive_ensure_dir "$root" "$account" 0700

  fs_uuid="$(findmnt -n -o UUID -T /mnt/mbox || true)"
  {
    printf '%s\n\n%s\n' "$mount_source" "$(hostname -f 2>/dev/null || hostname)"
    if [[ -n "$fs_uuid" ]]; then printf '%s\n' "$fs_uuid"; fi
  } | pi_archive_write_marker "$marker" "$account"

  helper_source="${mbox_script_dir}/pi-archive-shell.py"
  [[ -f "$helper_source" && ! -L "$helper_source" ]] || { echo "error: helper source is missing: $helper_source" >&2; return 1; }
  pi_archive_ensure_dir "$(dirname "$helper_path")" root 0755
  [[ ! -L "$helper_path" ]] || { echo "error: refusing symlinked helper destination: $helper_path" >&2; return 1; }
  install -m 0755 -o root -g root "$helper_source" "$helper_path"
  state="$(stat -c '%u:%a' "$helper_path")"
  [[ "$state" == "0:755" ]] || { echo "error: installed helper must be root-owned mode 0755: $helper_path" >&2; return 1; }

  pi_archive_ensure_log_file "$log_path" "$account"
  forced="$(pi_archive_forced_command "$root" "$marker" "$rsync_binary" "$helper_path" "$python_bin" "$log_path")"
  pub=""
  if [[ -n "${DZN_ARCHIVE_SSH_PUBLIC_KEY:-}" ]]; then
    pub="$DZN_ARCHIVE_SSH_PUBLIC_KEY"
  elif [[ -e "${key_file}.pub" || -L "${key_file}.pub" ]]; then
    pub="$(pi_archive_read_public_key "${key_file}.pub")" || return 1
  else
    echo "error: provide the archive public key in ${key_file}.pub or DZN_ARCHIVE_SSH_PUBLIC_KEY" >&2
    return 1
  fi
  pi_archive_write_authorized_key "$key_file" "$pub" "$forced" "$account"
  pi_archive_validate_authorized_keys "$key_file" "$forced" "$account"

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
      pi_archive_forced_command "$archive_root" "$archive_marker" "$archive_rsync_binary" "$archive_helper_path" "$archive_python" "$archive_log_path"
      printf '\n'
      ;;
    --validate-authorized-keys)
      shift
      [[ $# -eq 1 ]] || { pi_archive_usage; return 2; }
      key_file="$1"
      pi_archive_resolve_config
      forced="$(pi_archive_forced_command "$archive_root" "$archive_marker" "$archive_rsync_binary" "$archive_helper_path" "$archive_python" "$archive_log_path")"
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
