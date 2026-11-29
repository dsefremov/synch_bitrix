#!/usr/bin/env bash
# stands/module.sh b24a install|uninstall|status — штатный установщик модуля из CLI на стенде.
# Модуль подключён к стенду монтированием (только чтение) из репозитория: см. stands/patch_compose.py.
set -euo pipefail
NAME=${1:?}; ACTION=${2:-status}; DOCKER=${DOCKER:-docker}
$DOCKER exec -i -u bitrix -e MODULE_ACTION="$ACTION" "${NAME}_php" php < "$(dirname "$0")/module.php"
