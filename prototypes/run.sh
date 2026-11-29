#!/usr/bin/env bash
# Запуск сценария прототипа на стенде, вывод сохраняется в ${SHOTS:-/workspace/b24-sync-shots}/logs/<сценарий>-<стенд>.log
#   prototypes/run.sh b24a p05_im_events
set -euo pipefail
NAME=${1:?stand}; SCRIPT=${2:?scenario}; DOCKER=${DOCKER:-docker}
LOGDIR=${SHOTS:-/workspace/b24-sync-shots}/logs; mkdir -p "$LOGDIR"
$DOCKER exec -u bitrix "${NAME}_php" php -d display_errors=1 "/opt/prototypes/$SCRIPT.php" "${@:3}" 2>&1 | tee "$LOGDIR/$SCRIPT-$NAME.log"
