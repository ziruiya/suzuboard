#!/bin/bash
set -euo pipefail

COMPOSER_VERSION="2.11.4"
COMPOSER_SHA256="564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de"
COMPOSER_URL="https://github.com/composer/composer/releases/download/${COMPOSER_VERSION}/composer.phar"

fetch_composer() {
  # D-P1-06: pinned Composer version, executed only after SHA-256 verification.
  rm -f composer.phar composer.phar.tmp
  wget -q "${COMPOSER_URL}" -O composer.phar.tmp
  echo "${COMPOSER_SHA256}  composer.phar.tmp" | sha256sum -c -
  mv composer.phar.tmp composer.phar
}

# F-O-01-42: refuse to run anywhere that is not this repository's root -
# below this script downloads and executes composer.phar, runs artisan and
# recursively chowns "$(pwd)"; in the wrong directory that is destructive.
repo_root="$(git rev-parse --show-toplevel 2>/dev/null || true)"
if [ -z "$repo_root" ] || [ "$repo_root" != "$(pwd)" ] || [ ! -f artisan ] || ! grep -q '"name": "ziruiya/suzuboard"' composer.json 2>/dev/null; then
  echo "init.sh must run from the root of the ziruiya/suzuboard checkout." >&2
  exit 1
fi

# F-O-01-41: never let the forced submodule update clobber local work.
if ! git diff --quiet || ! git diff --cached --quiet; then
  echo "Working tree has uncommitted changes. Commit or stash them first; refusing to overwrite local state." >&2
  exit 1
fi
if ! git submodule foreach --recursive --quiet 'git diff --quiet && git diff --cached --quiet'; then
  echo "A submodule has uncommitted changes. Commit or stash them first; refusing to overwrite local state." >&2
  exit 1
fi

fetch_composer
php composer.phar install --no-interaction --no-dev
git submodule update --init --recursive --force
php artisan xboard:install

if [ -f "/etc/init.d/bt" ] || [ -f "/.dockerenv" ]; then
  chown -R www:www "$(pwd)"
fi

if [ -d ".docker/.data" ]; then
  [ ! -L .docker/.data ] || exit 1
  find .docker/.data -type d -exec chmod 700 {} +
  find .docker/.data -type f -exec chmod 600 {} +
fi
