#!/bin/bash
# Manual fast-forward only. Never use for governed candidate delivery or acceptance.
set -euo pipefail

if [ ! -d ".git" ]; then
  echo "Please deploy using Git."
  exit 1
fi

if ! command -v git &> /dev/null; then
    echo "Git is not installed! Please install git and try again."
    exit 1
fi

repo_root="$(pwd)"

add_safe_directory() {
  local dir="$1"

  git config --global --get-all safe.directory | grep -Fx "$dir" > /dev/null || git config --global --add safe.directory "$dir"
}

add_safe_directory "$repo_root"
add_safe_directory "$repo_root/public/assets/admin"

# D-P1-06: safe update path. The old script hard-reset the tree to
# origin/master, deleted composer.lock and ran a full dependency update,
# silently discarding local state and the reviewed, pinned dependency set.
# Equivalent safe behaviour: refuse to run on a dirty tree (nothing is
# clobbered), fast-forward only, and install exactly what the committed
# lockfile pins.
# F-O-01-58: porcelain covers untracked files too (plain git diff misses
# them), and submodule-internal changes are checked separately - the old
# diff-only guard did not cover either, yet the forced submodule update
# below could still clobber them.
if [ -n "$(git status --porcelain)" ]; then
  echo "Working tree is not clean (modified, staged or untracked files present). Commit or stash them first; refusing to overwrite local state."
  exit 1
fi
if ! git submodule foreach --recursive --quiet 'git diff --quiet && git diff --cached --quiet && test -z "$(git status --porcelain)"'; then
  echo "A submodule has uncommitted or untracked changes. Commit or stash them first; refusing to overwrite local state."
  exit 1
fi

git fetch --all
git pull --ff-only origin main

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

fetch_composer
# Install from the committed lockfile; never delete it, never `composer update`.
php composer.phar install --no-interaction --no-dev
git submodule update --init --recursive --force
php artisan xboard:update

if [ -f "/etc/init.d/bt" ] || [ -f "/.dockerenv" ]; then
  chown -R www:www "$(pwd)"
fi

if [ -d ".docker/.data" ]; then
  [ ! -L .docker/.data ] || exit 1
  find .docker/.data -type d -exec chmod 700 {} +
  find .docker/.data -type f -exec chmod 600 {} +
fi
