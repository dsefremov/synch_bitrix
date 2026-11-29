#!/usr/bin/env bash
# stands/tasks.sh <stand> <действие> ['{"json":"аргументы"}'] — список действий и аргументов в шапке stands/tasks.php
# STUB_SECRET (необязательно) — пароль для user_add: через временный env-файл 0600, не в командной строке
# (sudo перед docker сбрасывает окружение, поэтому не «-e STUB_SECRET»)
set -euo pipefail
NAME=${1:?}; ACTION=${2:-state}; ARGS=${3:-'{}'}; DOCKER=${DOCKER:-docker}
ENVF=()
if [ -n "${STUB_SECRET:-}" ]; then
    tmp=$(umask 077; mktemp); trap 'rm -f "$tmp"' EXIT
    printf 'STUB_SECRET=%s\n' "$STUB_SECRET" > "$tmp"; ENVF=(--env-file "$tmp")
fi
$DOCKER exec -i -u bitrix -e STUB_ACTION="$ACTION" -e STUB_ARGS="$ARGS" "${ENVF[@]}" "${NAME}_php" php < "$(dirname "$0")/tasks.php"
