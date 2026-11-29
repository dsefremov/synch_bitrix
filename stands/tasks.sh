#!/usr/bin/env bash
# stands/tasks.sh <stand> <действие> ['{"json":"аргументы"}'] — список действий и аргументов в шапке stands/tasks.php
set -euo pipefail
NAME=${1:?}; ACTION=${2:-state}; ARGS=${3:-'{}'}; DOCKER=${DOCKER:-docker}
$DOCKER exec -i -u bitrix -e STUB_ACTION="$ACTION" -e STUB_ARGS="$ARGS" "${NAME}_php" php < "$(dirname "$0")/tasks.php"
