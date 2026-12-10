#!/usr/bin/env bash
# Настройка установленного портала: server_name, автообновления выкл., агенты на cron.
#   stands/configure.sh b24a
set -euo pipefail
NAME=${1:?}; DOCKER=${DOCKER:-docker}
# dev-стенд: подробный вывод исключений
$DOCKER exec -u bitrix "${NAME}_php" sed -i "s/'debug' => false/'debug' => true/" /opt/www/bitrix/.settings.php
$DOCKER exec -i -u bitrix -e STAND_NAME="$NAME" "${NAME}_php" php < "$(dirname "$0")/configure.php"
# кеш, собранный мастером до выбора шаблона, даёт «Шаблон не найден» в публичной части
$DOCKER exec -u bitrix "${NAME}_php" sh -c 'rm -rf /opt/www/bitrix/managed_cache/* /opt/www/bitrix/cache/* /opt/www/bitrix/stack_cache/*'
