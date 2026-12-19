#!/bin/bash
# Generate nginx.conf from template with staging-local panel host + gate key.
set -euo pipefail
cd "$(dirname "$0")"
[ -f panel-host.txt ] || echo "panel-$(head -c6 /dev/urandom | od -An -tx1 | tr -d ' \n').staging.test" > panel-host.txt
[ -f panel-key.txt ] || head -c16 /dev/urandom | od -An -tx1 | tr -d ' \n' > panel-key.txt
chmod 600 panel-key.txt panel-host.txt
sed -e "s/__PANEL_HOST__/$(cat panel-host.txt)/" -e "s/__PANEL_KEY__/$(cat panel-key.txt)/" nginx.conf.template > nginx.conf
chmod 600 nginx.conf
docker compose up -d
