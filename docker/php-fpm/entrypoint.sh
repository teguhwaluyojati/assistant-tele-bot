#!/bin/sh
set -eu

socket_path=/run/php-fpm/app.sock

if [ -S "$socket_path" ]; then
    rm -f "$socket_path"
elif [ -e "$socket_path" ]; then
    echo "Refusing to remove a non-socket path at $socket_path" >&2
    exit 1
fi

exec "$@"
