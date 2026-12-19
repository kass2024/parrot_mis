#!/usr/bin/env python3
"""Deploy the pushed local HEAD to the visaeofi cPanel checkout over SSH."""
from __future__ import annotations

import argparse
import random
import subprocess
import sys
from pathlib import Path

import paramiko

LOCAL = Path(__file__).resolve().parents[1]
CONFIG_FILE = Path(__file__).resolve().parent / ".env.cpanel"


def load_config() -> dict[str, str]:
    cfg: dict[str, str] = {}
    if CONFIG_FILE.is_file():
        for raw in CONFIG_FILE.read_text(encoding="utf-8", errors="replace").splitlines():
            line = raw.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            key, value = line.split("=", 1)
            cfg[key.strip()] = value.strip().strip("\"'")
    import os

    for key in ("CPANEL_HOST", "CPANEL_PORT", "CPANEL_USER", "CPANEL_PASS", "CPANEL_PATH", "CPANEL_BRANCH"):
        if os.environ.get(key):
            cfg[key] = os.environ[key]
    required = ("CPANEL_HOST", "CPANEL_PORT", "CPANEL_USER", "CPANEL_PASS", "CPANEL_PATH")
    missing = [key for key in required if not cfg.get(key)]
    if missing:
        raise SystemExit("Missing cPanel config: " + ", ".join(missing))
    cfg.setdefault("CPANEL_BRANCH", "main")
    return cfg


def local_git(*args: str) -> str:
    result = subprocess.run(
        ["git", "-C", str(LOCAL), *args],
        check=True,
        capture_output=True,
        text=True,
    )
    return result.stdout.strip()


def connect(cfg: dict[str, str]) -> paramiko.SSHClient:
    client = paramiko.SSHClient()
    client.set_missing_host_key_policy(paramiko.AutoAddPolicy())
    client.connect(
        cfg["CPANEL_HOST"],
        port=int(cfg["CPANEL_PORT"]),
        username=cfg["CPANEL_USER"],
        password=cfg["CPANEL_PASS"],
        timeout=30,
    )
    return client


def run(client: paramiko.SSHClient, command: str, timeout: int = 180) -> tuple[int, str, str]:
    print(">>>", command)
    _, stdout, stderr = client.exec_command(command, timeout=timeout)
    out = stdout.read().decode("utf-8", errors="replace")
    err = stderr.read().decode("utf-8", errors="replace")
    code = stdout.channel.recv_exit_status()
    if out.strip():
        print(out.rstrip())
    if err.strip():
        print("STDERR:", err.rstrip(), file=sys.stderr)
    return code, out, err


def apply_migration(client: paramiko.SSHClient, cfg: dict[str, str], rel_path: str) -> None:
    remote = cfg["CPANEL_PATH"]
    token = f"{random.randint(100000, 999999)}"
    temp_php = f"/tmp/visaeofi_migration_{token}.php"
    code = f"""<?php
declare(strict_types=1);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
chdir({remote!r});
require {remote!r} . '/db.php';
$sql = file_get_contents({remote!r} . '/' . {rel_path!r});
if ($sql === false || trim($sql) === '') {{
    fwrite(STDERR, "Migration file is empty or missing.\\n");
    exit(2);
}}
if (!$conn->multi_query($sql)) {{
    fwrite(STDERR, "Migration failed: " . $conn->error . "\\n");
    exit(3);
}}
while ($conn->more_results() && $conn->next_result()) {{}}
echo "MIGRATION_OK " . {rel_path!r} . PHP_EOL;
"""
    sftp = client.open_sftp()
    with sftp.file(temp_php, "w") as handle:
        handle.write(code)
    sftp.close()
    try:
        status, _, _ = run(client, f"php {temp_php}", timeout=120)
        if status != 0:
            raise SystemExit(f"Migration failed: {rel_path}")
    finally:
        client.exec_command(f"rm -f {temp_php}")


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--migration", action="append", default=[], help="Migration SQL path relative to repo root")
    parser.add_argument("--skip-push-check", action="store_true", help="Do not verify HEAD is on origin/main")
    args = parser.parse_args()

    cfg = load_config()
    target = local_git("rev-parse", "HEAD")
    branch = cfg["CPANEL_BRANCH"]
    if not args.skip_push_check:
        remote_main = local_git("ls-remote", "origin", f"refs/heads/{branch}").split()[0]
        if remote_main != target:
            raise SystemExit(f"Local HEAD {target} is not on origin/{branch} ({remote_main}). Push first.")
    print(f"Target commit: {target}")

    for rel in args.migration:
        if not (LOCAL / rel).is_file():
            raise SystemExit(f"Missing local migration file: {rel}")

    remote = cfg["CPANEL_PATH"]
    client = connect(cfg)
    try:
        run(client, f"cd {remote} && git status --short")
        run(client, f"cd {remote} && git fetch origin {branch}")
        current = run(client, f"cd {remote} && git rev-parse HEAD")[1].strip()
        status, out, err = run(client, f"cd {remote} && git merge --ff-only origin/{branch}", timeout=180)
        if status != 0:
            raise SystemExit("Remote fast-forward merge failed. Review cPanel working tree before retrying.")
        new_head = run(client, f"cd {remote} && git rev-parse HEAD")[1].strip()
        if new_head != target:
            raise SystemExit(f"Remote HEAD {new_head} does not match target {target}.")

        changed = local_git("diff", "--name-only", f"{current}..{new_head}").splitlines()
        php_files = [rel.strip() for rel in changed if rel.strip().endswith(".php")]
        for rel in php_files:
            status, _, _ = run(client, f"php -l {remote}/{rel}", timeout=60)
            if status != 0:
                raise SystemExit(f"PHP lint failed on {rel}")

        for rel in args.migration:
            apply_migration(client, cfg, rel)

        run(client, f"cd {remote} && git status --short")
        run(client, f"cd {remote} && git rev-parse HEAD")
        print(f"Deployed {current[:12]} -> {new_head[:12]}")
    finally:
        client.close()


if __name__ == "__main__":
    main()