#!/usr/bin/env bash
# Приёмка #33–34, п. 5: напоминания пользователя в задаче по GUID задачи и пользователя (ADR-034) — создание, правка,
# удаление в обе стороны как в карточке задачи (Add/Update/DeleteReminderCommand tasks 26.1100: у правки и удаления
# событий нет — их находит наблюдение воркера), «за N до срока» пересчитывает ядро получателя.
#   DOCKER="sudo docker" stands/e2e-reminders.sh
set -euo pipefail
cd "$(dirname "$0")"
DOCKER=${DOCKER:-docker}; export DOCKER
A=b24a; B=b24b
step() { echo; echo "=== $(date +%H:%M:%S) $*"; }
t() { ./tasks.sh "$@"; }
q() { python3 -c "
import json,sys
raw=sys.stdin.read()
try: d=json.loads(raw)
except ValueError: sys.exit('не JSON: '+raw[:600])
print(eval(sys.argv[1]))" "$@"; }
work() { ./worker.sh "$1" "${@:2}"; }
sync() { for i in 1 2 3; do work $A >/dev/null; work $B >/dev/null; done; }
FAILS=0
check() { if [ "$2" = "True" ]; then echo "OK: $1"; else echo "FAIL: $1 ($2)"; FAILS=$((FAILS+1)); fi; }
T="[x for x in d['tasks'] if x['GUID']==sys.argv[2]][0]"
rem() { t "$1" state | q "$T['REMINDERS']" "$2"; }
items() { t "$1" state | q "json.dumps($T['REMINDERS'].get('ts_ivan',{}).get('ITEMS',[]), sort_keys=True)" "$2"; }
remout() { t "$1" state | q "max([int(o['SEQ'] or 0) for o in d['outbox'] if o['ENTITY_TYPE']=='reminder'] or [0])"; }  # последний seq набора

step "0. Чистое состояние; фоновый воркер cron снят на время сценария"
for s in $A $B; do
    $DOCKER exec -u root ${s}_cron rm -f /etc/periodic/1min/tasksync /etc/periodic/1min/tasksync-reconcile /etc/periodic/1min/bitrix-agents
    while $DOCKER exec ${s}_cron pgrep -f 'cli/(worker|reconcile).php|php_interface/cron_events.php' >/dev/null; do sleep 2; done
done
trap './cron.sh $A $B >/dev/null' EXIT
for s in $A $B; do t $s reset | q "(d['node'], len(d['tasks']))"; done
work $A --hello >/dev/null; work $B --hello >/dev/null
t $A user_add '{"login":"ts_ivan","email":"ts_ivan@corp.test"}' >/dev/null
DL=$(date -u -d '+2 days' +%Y-%m-%dT%H:00:00Z)
G=$(t $A task_add "{\"title\":\"TS: напоминания\",\"responsible\":\"ts_ivan\",\"deadline\":\"$DL\"}" | q "d['guid']")
sync

step "1. $A: ts_ivan ставит два напоминания (на дату через час — себе, за час до срока — ответственному на почту)"
t $A rem_add "{\"guid\":\"$G\",\"login\":\"ts_ivan\",\"as\":\"ts_ivan\",\"item\":{\"remindBy\":\"date\",\"remindVia\":\"notification\",\"recipient\":\"myself\",\"in\":3600}}" | q "(d['ok'], d['errors'])"
t $A rem_add "{\"guid\":\"$G\",\"login\":\"ts_ivan\",\"as\":\"ts_ivan\",\"item\":{\"remindBy\":\"deadline\",\"remindVia\":\"email\",\"recipient\":\"responsible\",\"before\":3600}}" | q "(d['ok'], d['errors'])"
sync
echo "$A: $(rem $A $G)"; echo "$B: $(rem $B $G)"
check "$B: набор ts_ivan как на $A (по GUID задачи и пользователя)" "$(python3 -c "import sys; print(sys.argv[1]==sys.argv[2] and sys.argv[1]!='[]')" "$(items $A $G)" "$(items $B $G)")"
check "$B: «за час до срока» — время ядра = срок − 3600" "$(t $B state | q "sorted($T['REMINDERS']['ts_ivan']['AT'])[-1] == int(__import__('datetime').datetime.fromisoformat(sys.argv[3].replace('Z','+00:00')).timestamp()) - 3600" "$G" "$DL")"

step "2. $B: ts_ivan переносит напоминание на дату (правка без события) — до $A"
t $B rem_update "{\"guid\":\"$G\",\"login\":\"ts_ivan\",\"as\":\"ts_ivan\",\"index\":0,\"item\":{\"remindBy\":\"date\",\"remindVia\":\"notification\",\"recipient\":\"myself\",\"in\":7200}}" | q "(d['ok'], d['errors'])"
sync
echo "$A: $(rem $A $G)"
check "$A: правка с $B дошла (набор совпадает)" "$(python3 -c "import sys; print(sys.argv[1]==sys.argv[2])" "$(items $A $G)" "$(items $B $G)")"
check "$A: одно напоминание на дату через ~2 ч" "$(t $A state | q "[i['nextRemindTs'] for i in $T['REMINDERS']['ts_ivan']['ITEMS'] if i['remindBy']=='date'] and abs([i['nextRemindTs'] for i in $T['REMINDERS']['ts_ivan']['ITEMS'] if i['remindBy']=='date'][0] - __import__('time').time() - 7200) < 600" "$G")"

step "3. Смена срока на $A: ядро каждого стенда пересчитывает «за час до срока» само, набор не отправляется"
before=$(remout $A); beforeB=$(remout $B)
DL2=$(date -u -d '+3 days' +%Y-%m-%dT%H:00:00+00:00)
t $A task_update "{\"guid\":\"$G\",\"fields\":{\"DEADLINE\":\"$DL2\"}}" >/dev/null
sync
check "наборы напоминаний не ушли пиру из-за смены срока ($before→$(remout $A), $beforeB→$(remout $B))" "$( [ "$(remout $A)" = "$before" ] && [ "$(remout $B)" = "$beforeB" ] && echo True || echo False)"
for s in $A $B; do check "$s: «за час до срока» пересчитано от нового срока" "$(t $s state | q "max($T['REMINDERS']['ts_ivan']['AT']) == int(__import__('datetime').datetime.fromisoformat(sys.argv[3]).timestamp()) - 3600" "$G" "$DL2")"; done

step "4. $A: удаление обоих напоминаний (без события) — на $B пусто"
t $A rem_delete "{\"guid\":\"$G\",\"login\":\"ts_ivan\",\"as\":\"ts_ivan\",\"index\":0}" | q "d['ok']"
t $A rem_delete "{\"guid\":\"$G\",\"login\":\"ts_ivan\",\"as\":\"ts_ivan\",\"index\":0}" | q "d['ok']"
sync
check "$B: у ts_ivan напоминаний нет" "$(t $B state | q "'ts_ivan' not in $T['REMINDERS']" "$G")"

step "5. Очереди"
for s in $A $B; do
    check "$s: outbox без failed/dead, inbox без ошибок" "$(t $s state | q "not any(o['STATUS'] in ('failed','dead','retry','pending') for o in d['outbox']) and not any(i['STATUS'] not in ('applied','conflict') for i in d['inbox'])")"
done
echo; echo "ИТОГ e2e-reminders: FAILS=$FAILS"
[ "$FAILS" -eq 0 ]
