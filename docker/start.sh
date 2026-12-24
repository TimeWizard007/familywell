#!/bin/sh
# The image's start command, so a self-hosted install is just `docker compose up -d`: no key to generate and no
# migrations to remember. familywell.co doesn't use this (App Platform has its own run_command and migrate job).
set -e

require_writable() {
    path="$1"
    if [ ! -d "$path" ] || [ ! -w "$path" ]; then
        echo "FamilyWell can't start: $path is missing or not writable by uid $(id -u)." >&2
        echo "Prepare storage ownership for the unprivileged runtime user before starting. Do not run this process as root." >&2
        exit 1
    fi
}

# Non-root runtime: fail closed when a required writable path is missing. Do not attempt to
# repair production ownership from the application process.
require_writable storage
require_writable bootstrap/cache
require_writable /tmp
require_writable /config
require_writable /data

mkdir -p \
    storage/app/private \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs

# Without APP_KEY every Octane worker dies at boot with FrankenPHP's vague "has not reached
# frankenphp_handle_request()" (issue #267). Make one on first start and keep it in the storage volume;
# config/app.php reads it from there. Never regenerated: a new key would log everyone out and make
# encrypted data unreadable.
if [ -z "$APP_KEY" ] && [ ! -s storage/app.key ]; then
    php artisan key:generate --show > storage/app.key
    echo "Generated an APP_KEY in storage/app.key (kept in the storage volume)."
fi

# Fresh installs get their tables and upgrades get new ones. Core and module schemas migrate separately.
# Failed migrations stop the container. Do not skip them and do not repair production data here.
php artisan migrate --force
php artisan modules:migrate

# Catch a boot failure here, where its real message can be printed. See docker/preflight.php.
php docker/preflight.php

exec php artisan octane:start --server=frankenphp --host=0.0.0.0 --port=8000
