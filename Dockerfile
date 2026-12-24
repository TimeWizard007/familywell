# Single image: FrankenPHP (runs Octane) + built frontend assets. Same image self-host and cloud.
# The official FrankenPHP digest is pinned so rebuilds stay on the accepted PHP 8.3 / Debian 13 lineage.
FROM node:22-alpine AS assets
WORKDIR /app
COPY package*.json ./
RUN npm ci
COPY . .
RUN npm run build

FROM dunglas/frankenphp:1-php8.3@sha256:5f8d5ae528ef306f7627412821677e1f2c018027bdfa9db997b3a1075f815d55 AS build
# Refuse to build on a PHP with known critical holes. A stale cached base (docker build without --pull) would
# otherwise quietly ship one. 8.3.36 fixes PHP2Shell (CVE-2026-109618/-109619, unauthenticated RCE, Oct 2026).
RUN php -r 'if (version_compare(PHP_VERSION, "8.3.36", "<")) { fwrite(STDERR, "PHP ".PHP_VERSION." is vulnerable (PHP2Shell). Rebuild with --pull to get 8.3.36+.\n"); exit(1); }'
# Apply currently published Debian updates from the official base repositories only. Do not add
# unapproved suites. Compilers stay in this build stage.
RUN apt-get update \
    && apt-get upgrade -y --no-install-recommends \
    && rm -rf /var/lib/apt/lists/*
# Pin phpredis to the accepted 6.3.0 runtime. PECL 6.4.0 (2026-12-22) currently fails to
# compile with the FrankenPHP-bundled installer because of the new phpser configure prompt.
RUN install-php-extensions pdo_pgsql pdo_sqlite intl bcmath opcache zip pcntl redis-6.3.0
# PHP's 2M default drops real receipt photos (iPhone JPEGs are several MB) before the app sees them,
# surfacing as "the receipt failed to upload". Raise the upload/body limits well above the app's cap.
RUN printf "upload_max_filesize=16M\npost_max_size=20M\nmemory_limit=256M\n" > "$PHP_INI_DIR/conf.d/uploads.ini"
# Production hardening from php.net's PHP2Shell advisory (CVE-2026-109618/-109619, Oct 2026), kept permanently:
# upload-progress tracking is one of the attacker-controlled memory-pressure paths and the app never uses it,
# and PHP errors must never reach the browser (Laravel already turns display_errors off; this covers anything
# that fails before Laravel boots). Not a substitute for a patched PHP: that comes from the base image.
RUN printf "session.upload_progress.enabled=0\ndisplay_errors=0\n" > "$PHP_INI_DIR/conf.d/hardening.ini"
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --prefer-dist --no-interaction
COPY . .
COPY --from=assets /app/public/build ./public/build
RUN composer install --no-dev --optimize-autoloader --no-interaction \
    && cp vendor/laravel/octane/src/Commands/stubs/frankenphp-worker.php public/frankenphp-worker.php \
    && chmod 644 public/frankenphp-worker.php \
    && rm -rf /root/.composer /root/.cache /tmp/pear

# Runtime stage: same official base, without the compiler toolchain, headers, Composer or curl(1).
# PHP uses libcurl; image health checks use PHP. perl-base remains because Debian marks it essential.
FROM dunglas/frankenphp:1-php8.3@sha256:5f8d5ae528ef306f7627412821677e1f2c018027bdfa9db997b3a1075f815d55 AS app
RUN php -r 'if (version_compare(PHP_VERSION, "8.3.36", "<")) { fwrite(STDERR, "PHP ".PHP_VERSION." is vulnerable (PHP2Shell). Rebuild with --pull to get 8.3.36+.\n"); exit(1); }'
RUN apt-get update \
    && apt-get upgrade -y --no-install-recommends \
    && apt-get install -y --no-install-recommends libpq5 libzip5 libicu76 \
    && apt-get purge -y --auto-remove \
        autoconf dpkg-dev file g++ gcc libc-dev make pkgconf re2c \
        gcc-14 g++-14 cpp cpp-14 gcc-14-x86-64-linux-gnu g++-14-x86-64-linux-gnu \
        cpp-14-x86-64-linux-gnu gcc-x86-64-linux-gnu g++-x86-64-linux-gnu cpp-x86-64-linux-gnu \
        binutils binutils-x86-64-linux-gnu libc6-dev libc-dev-bin linux-libc-dev \
        libstdc++-14-dev perl curl \
    && rm -rf /var/lib/apt/lists/*
COPY --from=build /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=build /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
COPY --from=build /app /app
WORKDIR /app
RUN php -r 'foreach (["pdo_pgsql","pdo_sqlite","intl","bcmath","redis","zip","pcntl"] as $ext) { if (! extension_loaded($ext)) { fwrite(STDERR, "missing extension $ext\n"); exit(1); } } if (! extension_loaded("Zend OPcache")) { fwrite(STDERR, "missing extension Zend OPcache\n"); exit(1); }' \
    && frankenphp version >/dev/null \
    && if (ldd /usr/local/bin/php; ldd /usr/local/bin/frankenphp; ldd /usr/local/lib/php/extensions/*/*.so) | grep -q "not found"; then echo "missing shared library" >&2; exit 1; fi
# The official binary carries cap_net_bind_service so it can bind :80/:443 as non-root.
# FamilyWell listens on 8000/8080, and cap_drop ALL plus that file capability makes exec fail
# with EPERM. Drop the file capability instead of granting the container a capability it does not need.
RUN setcap -r /usr/local/bin/frankenphp \
    && getcap /usr/local/bin/frankenphp | grep -q cap_net_bind_service && exit 1 || true
# Dedicated unprivileged runtime identity. UID/GID 10001 is stable and unused by Debian system users.
# Application code stays root-owned and non-writable. Only storage, bootstrap/cache, Caddy state and
# the existing sticky /tmp need to be writable at runtime.
RUN groupadd --gid 10001 familywell \
    && useradd --uid 10001 --gid familywell --home-dir /tmp --shell /usr/sbin/nologin --no-create-home familywell \
    && mkdir -p storage/app/private storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache /config /data \
    && chown -R familywell:familywell storage bootstrap/cache /config /data \
    && chmod -R u+rwX,g+rwX storage bootstrap/cache /config /data \
    && chmod 755 /app
ENV HOME=/tmp
USER 10001:10001
# One production-grade image: FrankenPHP serves Octane (multi-threaded), no nginx+php-fpm to orchestrate.
# Octane keeps the app in memory between requests, so tenant state must never live in a raw static (see tenancy).
EXPOSE 8000 8080
# Role-aware: application /up, Reverb :8080, scheduler heartbeat. See docker/healthcheck.php.
HEALTHCHECK --interval=30s --timeout=5s --start-period=120s --retries=3 \
    CMD ["php", "/app/docker/healthcheck.php"]
# Generates APP_KEY on first start and runs migrations, then starts Octane. See docker/start.sh.
CMD ["docker/start.sh"]
