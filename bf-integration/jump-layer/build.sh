#!/bin/bash
# Generate nginx.conf from template with staging-local panel host + gate key.
#
# F-O-01-16: the gate key and the generated nginx.conf (which embeds it)
# live in the state directory OUTSIDE the repository tree
# (JUMP_LAYER_STATE_DIR, default /root/jump-layer-staging - the same place
# run-tests*.sh read them from). Nothing secret is written into the
# checkout, so a stray `git add` can no longer commit the key.
set -euo pipefail
cd "$(dirname "$0")"
STATE_DIR="${JUMP_LAYER_STATE_DIR:-/root/jump-layer-staging}"
mkdir -p "$STATE_DIR"
chmod 700 "$STATE_DIR"
HOST_FILE="$STATE_DIR/panel-host.txt"
KEY_FILE="$STATE_DIR/panel-key.txt"
[ -f "$HOST_FILE" ] || echo "panel-$(head -c6 /dev/urandom | od -An -tx1 | tr -d ' \n').staging.test" > "$HOST_FILE"
[ -f "$KEY_FILE" ] || head -c16 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$KEY_FILE"
chmod 600 "$KEY_FILE" "$HOST_FILE"
PANEL_HOST="$(cat "$HOST_FILE")"
PANEL_KEY="$(cat "$KEY_FILE")"
# F-O-01-15: validate before templating - a host or key containing sed or
# nginx metacharacters (/, &, newline, whitespace, quotes) would otherwise
# corrupt the sed expression or inject arbitrary nginx directives.
if ! printf '%s' "$PANEL_HOST" | grep -Eq '^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$'; then
  echo "panel host has an invalid format: $HOST_FILE" >&2; exit 1
fi
if ! printf '%s' "$PANEL_KEY" | grep -Eq '^[A-Fa-f0-9]{32}$'; then
  echo "panel key must be exactly 32 hex characters: $KEY_FILE" >&2; exit 1
fi
sed -e "s/__PANEL_HOST__/$PANEL_HOST/" -e "s/__PANEL_KEY__/$PANEL_KEY/" nginx.conf.template > "$STATE_DIR/nginx.conf"
chmod 600 "$STATE_DIR/nginx.conf"
export JUMP_LAYER_STATE_DIR="$STATE_DIR"
docker compose up -d
