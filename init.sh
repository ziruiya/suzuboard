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

fetch_composer
php composer.phar install --no-interaction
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
