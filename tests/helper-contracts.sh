#!/usr/bin/env bash
# Root-free contract checks for privileged-helper parsing and validation.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
bash -n "$ROOT/install.sh"
bash -n "$ROOT/panel/bin/nebula-helper"
"$ROOT/panel/bin/nebula-helper" helper-self-test

# New privileged actions must reject malformed arguments before touching
# anything (these run unprivileged, so they can only exercise validation).
expect_reject() {
  local why="$1"; shift
  if "$ROOT/panel/bin/nebula-helper" "$@" >/dev/null 2>&1; then
    echo "helper accepted: $why" >&2
    exit 1
  fi
}
expect_reject "bad site id for backup" site-backup not-a-site x-20260101-000000.tar.gz
expect_reject "system database in backup" site-backup 0123456789abcdef0123456789abcdef x-20260101-000000.tar.gz mysql
expect_reject "injected database name" site-backup 0123456789abcdef0123456789abcdef x-20260101-000000.tar.gz 'db;rm'
expect_reject "bad restore mode" site-restore 0123456789abcdef0123456789abcdef x-20260101-000000.tar.gz maybe
expect_reject "empty restore" site-restore 0123456789abcdef0123456789abcdef x-20260101-000000.tar.gz no
expect_reject "extract outside root" file-extract /etc/passwd /tmp out
expect_reject "unknown power action" system-power halt
expect_reject "unknown power option" system-power reboot now
expect_reject "log path traversal" log-read-file /var/log/nginx/../../etc/shadow.log 100
expect_reject "log path outside the allowlist" log-read-file /etc/shadow 100
expect_reject "raw SQL action removed" db-query U0VMRUNUIDE7
expect_reject "unknown database action" db-action shell
expect_reject "web app outside the web root" pma-remove /etc
expect_reject "web app wrong name" webmail-remove /var/www/html/data
expect_reject "ssh key for a system user" ssh-key-add root c3NoLWVkMjU1MTkgQUFBQQ==
expect_reject "file op outside the root" file-chmod /etc/shadow 777
expect_reject "special permission bits" file-chmod /srv/nebula/sites/x 4755
# Self-updates name a commit; the panel can no longer hand root a tree.
expect_reject "update from a staged folder" panel-update /var/www/html/panel/data/_update/x/panel
expect_reject "update from a short ref" panel-update main
expect_reject "update from an abbreviated commit" panel-update daf4a9d
expect_reject "migration with arguments" security-migrate now
expect_reject "web-app refresh with an unknown option" webapps-refresh --all
expect_reject "loopback guard with arguments" loopback-guard 8080
# The detached package worker is only reachable from systemd-run, never sudo.
expect_reject "package worker without systemd-run" __package-worker /run/nebula-panel-ops/op.AAAAAAAA 1 pma-install /tmp/x
# Arguments on stdin (how the panel calls it) go through the same validation.
expect_stdin_reject() {
  local why="$1" cmd="$2"; shift 2
  if { (( $# )) && printf '%s\0' "$@"; true; } | "$ROOT/panel/bin/nebula-helper" --args-on-stdin "$cmd" >/dev/null 2>&1; then
    echo "helper accepted over stdin: $why" >&2
    exit 1
  fi
}
"$ROOT/panel/bin/nebula-helper" --args-on-stdin helper-self-test </dev/null >/dev/null
expect_stdin_reject "unknown power action" system-power halt
expect_stdin_reject "log path outside the allowlist" log-read-file /etc/shadow 100
expect_stdin_reject "special permission bits" file-chmod /srv/nebula/sites/x 4755
expect_stdin_reject "package worker" __package-worker /run/nebula-panel-ops/op.AAAAAAAA 1 pma-install /tmp/x
expect_reject "stdin mode with extra arguments" --args-on-stdin system-power reboot
expect_reject "backup unit with arguments" scheduler-backups now
expect_reject "job unit with a made-up id" panel-job ../../etc/passwd
expect_reject "job unit without an id" panel-job
echo "helper argument validation contracts passed"
