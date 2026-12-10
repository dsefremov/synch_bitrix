#!/usr/bin/env bash
# stands/cron.sh b24a [b24b…] — воркер синхронизации из cron-контейнера стенда раз в минуту (ARCH.md 3.4).
# Воркер — отдельная задача cron (модуль от агентов не зависит); рядом — ночная сверка по хэшам (#30,
# cli/reconcile.php --hashes --if-due) и агенты портала: штатный modules/main/tools/cron_events.php агенты не
# выполняет (CheckAgents ставится только при check_agents=Y), поэтому php_interface/cron_events.php
# (его пишет stands/configure.php). Записи живут в контейнере: повторять после пересоздания стенда.
set -euo pipefail
DOCKER=${DOCKER:-docker}
for s in "$@"; do
    $DOCKER exec -i -u root "${s}_cron" sh -c 'cat > /etc/periodic/1min/tasksync && chmod 755 /etc/periodic/1min/tasksync' <<'SH'
#!/bin/sh
# dsefremov.tasksync: воркер (блокировка БД tasksync_worker исключает параллельный запуск)
su - bitrix -c 'php -f /opt/www/local/modules/dsefremov.tasksync/cli/worker.php -- --loop=50 >> /tmp/tasksync-worker.log 2>&1'
SH
    # ночная сверка по хэшам (#30): проверка расписания раз в минуту, прогон — раз в сутки после reconcile_at;
    # отдельный процесс и блокировка tasksync_reconcile — живую отправку воркера не блокирует
    $DOCKER exec -i -u root "${s}_cron" sh -c 'cat > /etc/periodic/1min/tasksync-reconcile && chmod 755 /etc/periodic/1min/tasksync-reconcile' <<'SH'
#!/bin/sh
su - bitrix -c 'php -f /opt/www/local/modules/dsefremov.tasksync/cli/reconcile.php -- --hashes --if-due >> /tmp/tasksync-reconcile.log 2>&1'
SH
    # агенты портала (если configure.php уже записал скрипт)
    $DOCKER exec -i -u root "${s}_cron" sh -c 'cat > /etc/periodic/1min/bitrix-agents && chmod 755 /etc/periodic/1min/bitrix-agents' <<'SH'
#!/bin/sh
[ -f /opt/www/bitrix/php_interface/cron_events.php ] && su - bitrix -c 'php -f /opt/www/bitrix/php_interface/cron_events.php >> /tmp/bitrix-agents.log 2>&1'
SH
    echo "$s: /etc/periodic/1min/tasksync, tasksync-reconcile и bitrix-agents установлены"
done
