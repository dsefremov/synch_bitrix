#!/usr/bin/env bash
# Этап 5, п. 7б: e2e-tasks сразу после штатной установки модуля, а не после reset. На обоих стендах: тестовые
# данные портала убираются (reset), модуль удаляется и ставится заново штатным установщиком (DoUninstall/DoInstall:
# таблицы, подписки, агент, номер схемы, restore_epoch), затем stands/e2e-tasks.sh с E2E_NO_RESET=1 — первый же
# task_add идёт в свежеустановленный модуль. Ключи пары живут в опциях модуля и удалением не стираются.
#   DOCKER="sudo docker" stands/e2e-tasks-after-install.sh 2>&1 | tee e2e-tasks-after-install.log
set -euo pipefail
cd "$(dirname "$0")"
DOCKER=${DOCKER:-docker}; export DOCKER
A=b24a; B=b24b
step() { echo; echo "=== $(date +%H:%M:%S) $*"; }

step "0. cron снят; тестовые данные портала убраны"
for s in $A $B; do
    $DOCKER exec -u root ${s}_cron rm -f /etc/periodic/1min/tasksync /etc/periodic/1min/tasksync-reconcile /etc/periodic/1min/bitrix-agents
    while $DOCKER exec ${s}_cron pgrep -f 'cli/(worker|reconcile).php|php_interface/cron_events.php' >/dev/null; do sleep 2; done
done
trap './cron.sh $A $B >/dev/null' EXIT
for s in $A $B; do ./tasks.sh $s reset >/dev/null; echo "$s: reset"; done

step "1. Модуль: штатное удаление и установка на обоих стендах"
for s in $A $B; do
    ./module.sh $s uninstall
    ./module.sh $s install
done

step "2. e2e-tasks без reset — сразу после установки"
E2E_NO_RESET=1 ./e2e-tasks.sh
