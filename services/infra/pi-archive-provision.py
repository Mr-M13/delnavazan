#!/usr/bin/env python3
"""No-follow filesystem primitives for mbox-provision.sh (root-run Pi provisioning).

Every path is opened component-by-component with O_DIRECTORY|O_NOFOLLOW, and files are
created/read/validated with O_NOFOLLOW relative to the verified parent directory descriptor.
This prevents an archive account from redirecting root provisioning through a planted symlink
in its home, .ssh directory, authorized_keys, .pub file or redacted operation log.
"""
import errno
import grp
import os
import pwd
import re
import secrets
import stat
import sys

SAFE_PATH = re.compile(r"^/[A-Za-z0-9._/-]+$")
KEY_TOKEN = re.compile(r"^[A-Za-z0-9+/=]+$")
KEY_TYPES = {
    "ssh-ed25519",
    "ssh-rsa",
    "ecdsa-sha2-nistp256",
    "ecdsa-sha2-nistp384",
    "ecdsa-sha2-nistp521",
    "sk-ssh-ed25519@openssh.com",
    "sk-ecdsa-sha2-nistp256@openssh.com",
}
MANAGED_SUFFIX = " dzn-archive-managed"


def fail(message: str) -> None:
    print(message, file=sys.stderr)
    raise SystemExit(1)


def safe_path(label: str, path: str) -> None:
    if (not isinstance(path, str) or not SAFE_PATH.match(path) or path == "/"
            or ".." in path or "//" in path or "\x00" in path):
        fail(f"error: {label} must be a normalized absolute path without unsupported characters: {path}")


def owner_ids(owner: str):
    if owner in ("", "-"):
        return None
    try:
        record = pwd.getpwnam(owner)
    except KeyError:
        fail(f"error: owner account does not exist: {owner}")
    return record.pw_uid, record.pw_gid


def split_parent(label: str, path: str):
    safe_path(label, path)
    parent, name = os.path.split(path)
    if not parent:
        parent = "/"
    if not name or name in (".", ".."):
        fail(f"error: {label} must name a file: {path}")
    return parent, name


def open_dir_chain(path: str, create_final: bool = False) -> int:
    safe_path("directory path", path)
    parts = [part for part in path.split("/") if part]
    fd = os.open("/", os.O_RDONLY | os.O_DIRECTORY)
    current = "/"
    try:
        for index, part in enumerate(parts):
            current = os.path.join(current, part)
            is_last = index == len(parts) - 1
            try:
                next_fd = os.open(part, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=fd)
            except FileNotFoundError:
                if not (create_final and is_last):
                    fail(f"error: directory is missing: {current}")
                try:
                    os.mkdir(part, 0o700, dir_fd=fd)
                except FileExistsError:
                    pass
                except OSError as error:
                    fail(f"error: cannot create directory {current}: {error.strerror}")
                try:
                    next_fd = os.open(part, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=fd)
                except OSError as error:
                    fail(f"error: refusing symlinked or non-directory path component: {current}")
            except OSError as error:
                if error.errno in (errno.ELOOP, errno.ENOTDIR):
                    fail(f"error: refusing symlinked or non-directory path component: {current}")
                fail(f"error: cannot open directory {current}: {error.strerror}")
            os.close(fd)
            fd = next_fd
        return fd
    except BaseException:
        try:
            os.close(fd)
        except OSError:
            pass
        raise


def read_all(fd: int, limit: int = 1024 * 1024) -> bytes:
    chunks = []
    total = 0
    while True:
        chunk = os.read(fd, 65536)
        if not chunk:
            return b"".join(chunks)
        total += len(chunk)
        if total > limit:
            fail("error: file exceeds the allowed size limit")
        chunks.append(chunk)


def write_all(fd: int, data: bytes) -> None:
    offset = 0
    while offset < len(data):
        offset += os.write(fd, data[offset:])


def validate_public_key(key: str) -> None:
    if not isinstance(key, str) or not key or "\n" in key or "\r" in key:
        fail("error: archive public key must be one non-empty line")
    parts = key.split()
    if len(parts) < 2:
        fail("error: archive public key is missing key material")
    if parts[0] not in KEY_TYPES:
        fail(f"error: unsupported archive public key type: {parts[0]}")
    if not KEY_TOKEN.match(parts[1]):
        fail("error: archive public key material is invalid")


def validate_authorized_lines(text: str, forced: str) -> None:
    if "\n" in forced or "\r" in forced or '"' in forced or "\\" in forced:
        fail("error: forced command contains unsupported characters")
    prefix = f'command="{forced}",restrict '
    managed = 0
    for line in text.splitlines():
        if not line.strip():
            continue
        if "/usr/bin/rrsync" in line:
            fail("error: authorized_keys still contains the retired rrsync forced command")
        if line.endswith(MANAGED_SUFFIX):
            if not line.startswith(prefix):
                fail("error: authorized_keys managed archive line has a mismatched forced command")
            managed += 1
            public_key = line[len(prefix):-len(MANAGED_SUFFIX)]
            validate_public_key(public_key)
    if managed != 1:
        fail("error: authorized_keys must contain exactly one managed archive key")


def cmd_ensure_dir(path: str, owner: str, mode_text: str) -> None:
    uid_gid = owner_ids(owner)
    try:
        mode = int(mode_text, 8)
    except ValueError:
        fail(f"error: invalid directory mode: {mode_text}")
    fd = open_dir_chain(path, create_final=True)
    try:
        info = os.fstat(fd)
        if not stat.S_ISDIR(info.st_mode):
            fail(f"error: path is not a directory: {path}")
        if uid_gid is not None:
            os.fchown(fd, uid_gid[0], uid_gid[1])
        os.fchmod(fd, mode)
    finally:
        os.close(fd)


def cmd_ensure_log(path: str, owner: str) -> None:
    parent, name = split_parent("log path", path)
    uid_gid = owner_ids(owner)
    flags = os.O_WRONLY | os.O_CREAT | os.O_APPEND | getattr(os, "O_NOFOLLOW", 0)
    parent_fd = open_dir_chain(parent, create_final=False)
    try:
        try:
            fd = os.open(name, flags, 0o600, dir_fd=parent_fd)
        except OSError as error:
            if error.errno in (errno.ELOOP, errno.ENOTDIR, errno.EISDIR):
                fail(f"error: refusing symlink or non-regular log path: {path}")
            fail(f"error: cannot open archive log {path}: {error.strerror}")
        try:
            info = os.fstat(fd)
            if not stat.S_ISREG(info.st_mode):
                fail(f"error: refusing symlink or non-regular log path: {path}")
            if uid_gid is not None:
                os.fchown(fd, uid_gid[0], uid_gid[1])
            os.fchmod(fd, 0o600)
        finally:
            os.close(fd)
    finally:
        os.close(parent_fd)


def cmd_read_pubkey(path: str) -> None:
    parent, name = split_parent("public key path", path)
    parent_fd = open_dir_chain(parent, create_final=False)
    try:
        try:
            fd = os.open(name, os.O_RDONLY | getattr(os, "O_NOFOLLOW", 0), dir_fd=parent_fd)
        except OSError as error:
            if error.errno in (errno.ELOOP, errno.ENOTDIR, errno.EISDIR):
                fail(f"error: refusing symlink or non-regular public key path: {path}")
            fail(f"error: cannot read public key {path}: {error.strerror}")
        try:
            info = os.fstat(fd)
            if not stat.S_ISREG(info.st_mode):
                fail(f"error: refusing symlink or non-regular public key path: {path}")
            text = read_all(fd, 16384).decode("utf-8")
        except UnicodeDecodeError:
            fail(f"error: public key is not valid UTF-8: {path}")
        finally:
            os.close(fd)
        lines = [line.strip() for line in text.splitlines() if line.strip()]
        if not lines:
            fail(f"error: public key file is empty: {path}")
        print(lines[0])
    finally:
        os.close(parent_fd)


def read_existing_authorized(parent_fd: int, name: str, path: str) -> str:
    try:
        fd = os.open(name, os.O_RDONLY | getattr(os, "O_NOFOLLOW", 0), dir_fd=parent_fd)
    except FileNotFoundError:
        return ""
    except OSError as error:
        if error.errno in (errno.ELOOP, errno.ENOTDIR, errno.EISDIR):
            fail(f"error: refusing symlink or non-regular authorized_keys: {path}")
        fail(f"error: cannot read authorized_keys {path}: {error.strerror}")
    try:
        info = os.fstat(fd)
        if not stat.S_ISREG(info.st_mode):
            fail(f"error: refusing symlink or non-regular authorized_keys: {path}")
        return read_all(fd).decode("utf-8")
    except UnicodeDecodeError:
        fail(f"error: authorized_keys is not valid UTF-8: {path}")
    finally:
        os.close(fd)


def cmd_write_authorized_key(key_file: str, public_key: str, forced: str, owner: str) -> None:
    parent, name = split_parent("authorized_keys path", key_file)
    validate_public_key(public_key)
    if "\n" in forced or "\r" in forced or '"' in forced or "\\" in forced:
        fail("error: forced command contains unsupported characters")
    uid_gid = owner_ids(owner)
    managed_line = f'command="{forced}",restrict {public_key}{MANAGED_SUFFIX}'
    parent_fd = open_dir_chain(parent, create_final=False)
    temp_name = None
    try:
        existing = read_existing_authorized(parent_fd, name, key_file)
        preserved = [
            line for line in existing.splitlines()
            if "/usr/bin/rrsync" not in line and not line.endswith(MANAGED_SUFFIX)
        ]
        content = "\n".join(preserved + [managed_line]) + "\n"
        validate_authorized_lines(content, forced)
        temp_name = f"{name}.tmp.{secrets.token_hex(8)}"
        flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL | getattr(os, "O_NOFOLLOW", 0)
        fd = os.open(temp_name, flags, 0o600, dir_fd=parent_fd)
        try:
            info = os.fstat(fd)
            if not stat.S_ISREG(info.st_mode):
                fail("error: refusing non-regular temporary authorized_keys file")
            write_all(fd, content.encode("utf-8"))
            if uid_gid is not None:
                os.fchown(fd, uid_gid[0], uid_gid[1])
            os.fchmod(fd, 0o600)
            os.fsync(fd)
        finally:
            os.close(fd)
        os.replace(temp_name, name, src_dir_fd=parent_fd, dst_dir_fd=parent_fd)
        temp_name = None
        os.fsync(parent_fd)
    finally:
        if temp_name is not None:
            try:
                os.unlink(temp_name, dir_fd=parent_fd)
            except OSError:
                pass
        os.close(parent_fd)


def cmd_validate_authorized_keys(key_file: str, forced: str, owner: str) -> None:
    parent, name = split_parent("authorized_keys path", key_file)
    uid_gid = owner_ids(owner)
    parent_fd = open_dir_chain(parent, create_final=False)
    try:
        try:
            fd = os.open(name, os.O_RDONLY | getattr(os, "O_NOFOLLOW", 0), dir_fd=parent_fd)
        except FileNotFoundError:
            fail(f"error: authorized_keys does not exist: {key_file}")
        except OSError as error:
            if error.errno in (errno.ELOOP, errno.ENOTDIR, errno.EISDIR):
                fail(f"error: refusing symlink or non-regular authorized_keys: {key_file}")
            fail(f"error: cannot read authorized_keys {key_file}: {error.strerror}")
        try:
            info = os.fstat(fd)
            if not stat.S_ISREG(info.st_mode):
                fail(f"error: refusing symlink or non-regular authorized_keys: {key_file}")
            if stat.S_IMODE(info.st_mode) != 0o600:
                fail(f"error: authorized_keys must have mode 0600: {key_file}")
            if uid_gid is not None and info.st_uid != uid_gid[0]:
                fail(f"error: authorized_keys must be owned by {owner}: {key_file}")
            text = read_all(fd).decode("utf-8")
        except UnicodeDecodeError:
            fail(f"error: authorized_keys is not valid UTF-8: {key_file}")
        finally:
            os.close(fd)
        validate_authorized_lines(text, forced)
    finally:
        os.close(parent_fd)


def cmd_write_marker(path: str, owner: str) -> None:
    parent, name = split_parent("mount marker path", path)
    uid_gid = owner_ids(owner)
    data = sys.stdin.buffer.read(4096)
    if not data or len(data) > 3072:
        fail("error: mount marker content is invalid")
    parent_fd = open_dir_chain(parent, create_final=False)
    temp_name = None
    try:
        temp_name = f"{name}.tmp.{secrets.token_hex(8)}"
        flags = os.O_WRONLY | os.O_CREAT | os.O_EXCL | getattr(os, "O_NOFOLLOW", 0)
        fd = os.open(temp_name, flags, 0o600, dir_fd=parent_fd)
        try:
            write_all(fd, data)
            if uid_gid is not None:
                os.fchown(fd, uid_gid[0], uid_gid[1])
            os.fchmod(fd, 0o600)
            os.fsync(fd)
        finally:
            os.close(fd)
        os.replace(temp_name, name, src_dir_fd=parent_fd, dst_dir_fd=parent_fd)
        temp_name = None
        os.fsync(parent_fd)
    finally:
        if temp_name is not None:
            try:
                os.unlink(temp_name, dir_fd=parent_fd)
            except OSError:
                pass
        os.close(parent_fd)


def main() -> int:
    if len(sys.argv) < 2:
        fail("usage: pi-archive-provision.py <ensure-dir|ensure-log|read-pubkey|write-authorized-key|validate-authorized-keys|write-marker> ...")
    command = sys.argv[1]
    args = sys.argv[2:]
    if command == "ensure-dir" and len(args) == 3:
        cmd_ensure_dir(args[0], args[1], args[2])
    elif command == "ensure-log" and len(args) == 2:
        cmd_ensure_log(args[0], args[1])
    elif command == "read-pubkey" and len(args) == 1:
        cmd_read_pubkey(args[0])
    elif command == "write-authorized-key" and len(args) == 4:
        cmd_write_authorized_key(args[0], args[1], args[2], args[3])
    elif command == "validate-authorized-keys" and len(args) in (2, 3):
        cmd_validate_authorized_keys(args[0], args[1], args[2] if len(args) == 3 else "-")
    elif command == "write-marker" and len(args) == 2:
        cmd_write_marker(args[0], args[1])
    else:
        fail("error: invalid provisioning helper invocation")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
