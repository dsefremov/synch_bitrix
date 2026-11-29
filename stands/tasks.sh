#!/usr/bin/env bash
# stands/tasks.sh <stand> <user_add|group_add|task_add|task_update|task_delete|task_restore|reset|state> ['{"json":"аргументы"}'] — см. stands/tasks.php
set -euo pipefail
NAME=${1:?}; ACTION=${2:-state}; ARGS=${3:-'{}'}; DOCKER=${DOCKER:-docker}
$DOCKER exec -i -u bitrix -e STUB_ACTION="$ACTION" -e STUB_ARGS="$ARGS" "${NAME}_php" php < "$(dirname "$0")/tasks.php"
