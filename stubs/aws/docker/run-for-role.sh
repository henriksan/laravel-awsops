#!/bin/sh
# docker/run-for-role.sh <command...>
#
# Runs a background program of docker/supervisord.conf (the queue workers and
# the scheduler) only in the containers that own them, chosen by
# CONTAINER_ROLE; elsewhere it idles instead of restarting in a loop. One
# image, two ECS services:
#   web:   Octane only
#   ops:   Octane, the queue workers and the scheduler
#   unset: everything, in one container
# Octane itself runs in every role and is not wrapped.
set -e

case "${CONTAINER_ROLE:-}" in
    "" | ops)
        exec "$@"
        ;;
    web)
        exec sleep infinity
        ;;
    *)
        echo "CONTAINER_ROLE must be web, ops or unset, not '${CONTAINER_ROLE}'" >&2
        exit 1
        ;;
esac
