FROM phpswoole/swoole:php8.2-alpine AS runtime

RUN php -r 'if (version_compare(PHP_VERSION, "8.2.35", "<")) { \
    fwrite(STDERR, "PHP >= 8.2.35 is required; found " . PHP_VERSION . "\n"); exit(1); \
}'

COPY --from=mlocati/php-extension-installer:2.12.3 /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2.10.3 /usr/bin/composer /usr/local/bin/composer

RUN CFLAGS="-O0" install-php-extensions pcntl && \
    CFLAGS="-O0 -g0" install-php-extensions bcmath && \
    IPE_PROCESSOR_COUNT=2 install-php-extensions zip

COPY --from=redis:8-alpine /usr/local/bin/redis-* /usr/local/bin/
RUN apk --no-cache add \
        shadow sqlite mysql-client mysql-dev mariadb-connector-c \
        git patch supervisor libssl3 libcrypto3 caddy && \
    redis-server --version && redis-cli --version && \
    addgroup -S -g 1000 www && \
    adduser -S -G www -u 1000 www && \
    (getent group redis || addgroup -S redis) && \
    (getent passwd redis || adduser -S -G redis -H -h /data redis) && \
    php -r 'foreach (["swoole", "pcntl", "posix", "bcmath", "pdo_mysql", "pdo_sqlite", "sockets", "zip", "igbinary", "redis"] as $ext) { if (!extension_loaded($ext)) { fwrite(STDERR, "Missing: {$ext}\n"); exit(1); } }'

FROM alpine:3.20 AS singbox

# Pinned sing-box used by the endpoint preflight probe engine
# (SB-Endpoint-01). Static binary; checksum verified at build time.
ARG SINGBOX_VERSION=v1.14.4
# TARGETARCH is supplied by buildx for the target platform (amd64/arm64).
ARG TARGETARCH
ARG SINGBOX_SHA256_AMD64=8f7c5f0651238850d96a0e488e5473cd77ec1a0098f63942e943f475a12057ca
ARG SINGBOX_SHA256_ARM64=b95e25f921dc5e17a4cf13327243d1177642c7e35425bf5372862c477c359f56
RUN apk --no-cache add curl tar gzip && \
    case "${TARGETARCH}" in \
        amd64) SINGBOX_ARCH="amd64"; SINGBOX_SHA256="${SINGBOX_SHA256_AMD64}" ;; \
        arm64) SINGBOX_ARCH="arm64"; SINGBOX_SHA256="${SINGBOX_SHA256_ARM64}" ;; \
        *) echo "Unsupported TARGETARCH: '${TARGETARCH}'" >&2; exit 1 ;; \
    esac && \
    test -n "${SINGBOX_SHA256}" && \
    curl -fsSL -o /tmp/sing-box.tar.gz "https://github.com/SagerNet/sing-box/releases/download/${SINGBOX_VERSION}/sing-box-${SINGBOX_VERSION#v}-linux-${SINGBOX_ARCH}-musl.tar.gz" && \
    echo "${SINGBOX_SHA256}  /tmp/sing-box.tar.gz" | sha256sum -c - && \
    tar -xzf /tmp/sing-box.tar.gz -C /tmp && \
    mv /tmp/sing-box-*/sing-box /usr/local/bin/sing-box && \
    chmod +x /usr/local/bin/sing-box && \
    /usr/local/bin/sing-box version

FROM runtime AS app
WORKDIR /www
COPY .docker /
COPY --from=singbox /usr/local/bin/sing-box /usr/local/bin/sing-box
# Build only the checked-out, reviewed repository content. No remote source clone.
COPY . /www/
# Build-time guard (R2-P1-08 / F-O-01-12): fail if credential/key material
# slipped past .dockerignore into the build context. Runs before composer
# install, so no vendor/ files exist yet to false-positive.
RUN set -eu; \
    offenders=$(find /www -type f \( -name '.env' -o -name '.env.*' -o -name '*.pem' -o -name '*.key' -o -name '*.p12' -o -name '*.pfx' -o -name '*.keystore' -o -name 'id_rsa*' -o -name 'id_ed25519*' -o -name 'id_ecdsa*' -o -name 'id_dsa*' -o -name '*service-account*.json' -o -name '*service_account*.json' -o -name 'googleCloudStorageKey*' -o -name 'key.json' -o -name 'credentials' -o -name 'credentials.json' -o -name '*.token' \) ! -name '.env.example' -print); \
    if [ -n "$offenders" ]; then echo "Sensitive files must not enter the image:" >&2; echo "$offenders" >&2; exit 1; fi

ARG VCS_REF=unknown
ARG APP_KEY
LABEL org.opencontainers.image.title="SuzuBoard" \
      org.opencontainers.image.source="https://github.com/ziruiya/suzuboard" \
      org.opencontainers.image.revision="${VCS_REF}"

RUN test -f /www/composer.json && \
    test -f /www/composer.lock && \
    test -s /www/public/assets/admin/index.html && \
    composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader && \
    php artisan storage:link && \
    chown -R root:root /www && chmod -R go-w /www && \
    mkdir -p storage/app storage/framework storage/logs storage/tmp storage/backup storage/theme storage/ops-registry public/theme public/plugins && \
    chown -R www:www storage/app storage/framework storage/logs storage/tmp storage/backup storage/theme storage/ops-registry public/theme public/plugins && \
    touch storage/update_pending && chown www:www storage/update_pending && \
    mkdir -p /data && chown redis:redis /data

COPY .docker/supervisor/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY .docker/caddy/Caddyfile /etc/caddy/Caddyfile
COPY .docker/php/zz-xboard.ini /usr/local/etc/php/conf.d/zz-xboard.ini
ENV ENABLE_WEB=true ENABLE_HORIZON=true ENABLE_REDIS=true ENABLE_WS_SERVER=true ENABLE_CADDY=true
EXPOSE 7001
COPY .docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh
ENTRYPOINT ["/entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]
