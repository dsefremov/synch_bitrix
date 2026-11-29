#!/usr/bin/env bash
# stands/worker.sh <stand> [аргументы cli/worker.php] — один прогон воркера синхронизации на стенде
set -euo pipefail
NAME=${1:?}; shift; DOCKER=${DOCKER:-docker}
$DOCKER exec -u bitrix "${NAME}_php" php -f /opt/www/local/modules/dsefremov.tasksync/cli/worker.php -- "$@"
