#!/usr/bin/env bash
# stands/cron.sh b24a [b24b…] — воркер синхронизации из cron-контейнера стенда раз в минуту (ARCH.md 3.4).
# На дистрибутиве стендов (main 26.150) cron_events.php агенты не выполняет (LAST_EXEC агентов = время установки),
# поэтому воркер ставится отдельной задачей cron; рядом — ночная сверка по хэшам (#30, cli/reconcile.php --hashes --if-due). Запись живёт в контейнере: повторять после пересоздания стенда.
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
    echo "$s: /etc/periodic/1min/tasksync и tasksync-reconcile установлены"
done
