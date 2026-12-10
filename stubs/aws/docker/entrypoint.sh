#!/bin/sh
# Starts the container: checks CONTAINER_ROLE (web, ops or unset), caches the
# production config from the task's environment, then runs supervisord
# (docker/supervisord.conf). One-off commands (migrations, artisan runs) are
# ECS command overrides and never pass through here.
set -e
case "${CONTAINER_ROLE:-}" in
    "" | web | ops) ;;
    *)
        echo "CONTAINER_ROLE must be web, ops or unset, not '${CONTAINER_ROLE}'" >&2
        exit 1
        ;;
esac
php artisan optimize --no-interaction || true
if [ -d vendor/filament/filament ]; then
    php artisan filament:optimize --no-interaction || true
fi
exec supervisord -c /etc/supervisor/conf.d/app.conf
