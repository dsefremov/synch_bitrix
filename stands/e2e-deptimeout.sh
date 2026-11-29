#!/usr/bin/env bash
# Сквозная проверка таймаута запроса зависимости (#28, опция dependency_request_minutes, этап 6):
#   запись о пользователе на стенде 1 потеряна (dead), задача с этим исполнителем на стенде 2 ждёт (parked);
#   при опции 1 мин стенд 2 не запрашивает раньше минуты, после — запрашивает сам (request), стенд 1 шлёт
#   текущее состояние пользователя обычной догонкой, задача применяется. Значение по умолчанию — 10 мин.
#   DOCKER="sudo docker" stands/e2e-deptimeout.sh 2>&1 | tee e2e-deptimeout.log
set -euo pipefail
cd "$(dirname "$0")"
. ./e2e-lib.sh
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
cli() { $DOCKER exec -u bitrix "${1}_php" php -f "/opt/www/local/modules/dsefremov.tasksync/cli/$2.php" -- "${@:3}"; }
FAILS=0
ok() { local what=$1 st=$2 expr=$3; shift 3; if [ "$(t "$st" state | q "bool($expr)" "$@")" = "True" ]; then echo "OK: $what"; else echo "FAIL: $what"; FAILS=$((FAILS+1)); fi; }
okj() { if [ "$(q "bool($2)")" = "True" ]; then echo "OK: $1"; else echo "FAIL: $1"; FAILS=$((FAILS+1)); fi; }
down() { $DOCKER stop ${B}_nginx >/dev/null; }
up() { $DOCKER start ${B}_nginx >/dev/null; sleep 2; }

step "0. Чистое состояние; фоновый воркер cron снят; на $B опция dependency_request_minutes=1"
for s in $A $B; do
    $DOCKER exec -u root ${s}_cron rm -f /etc/periodic/1min/tasksync /etc/periodic/1min/tasksync-reconcile /etc/periodic/1min/bitrix-agents
    while $DOCKER exec ${s}_cron pgrep -f 'cli/(worker|reconcile).php|php_interface/cron_events.php' >/dev/null; do sleep 2; done
done
trap 'up >/dev/null 2>&1 || true; t $B option "{\"name\":\"dependency_request_minutes\",\"value\":\"10\"}" >/dev/null 2>&1 || true; ./cron.sh $A $B >/dev/null' EXIT
for s in $A $B; do t $s reset | q "(d['node'], len(d['tasks']))"; done
clij() { cli "$@" || true; }
clij $B status | okj "$B: по умолчанию запрос зависимости через 10 мин" "d['dependency_request_minutes']==10"
t $B option '{"name":"dependency_request_minutes","value":"1"}' >/dev/null
clij $B status | okj "$B: опция применена — 1 мин" "d['dependency_request_minutes']==1"
work $A --hello >/dev/null; work $B --hello >/dev/null

step "1. Пользователь и задача с ним на $A; запись о пользователе потеряна (dead), задача — нет"
down
LOGIN="ts_dep_$(date +%s)"
t $A user_add "{\"login\":\"$LOGIN\",\"email\":\"$LOGIN@corp.test\",\"name\":\"Зависимость\"}" | q "('user', d['id'])"
GT=$(newtask $A "{\"title\":\"TS: DEP-исполнитель потерян\",\"responsible\":\"$LOGIN\"}")
work $A >/dev/null || true
t $A dead '{"type":"user"}' | q "('dead (user)', d['dead'])"
up
echo "пауза 37 с: повтор задачи после backoff (30 с ±20 %)"; sleep 37
for i in $(seq 12); do
    work $A >/dev/null || true; work $B >/dev/null || true
    [ "$(t $B state | q "any(x['GUID']==sys.argv[2].replace('-','') for x in d['inbox_parked'])" "$GT")" = "True" ] && break
    sleep 5
done
ok "$B: задача ждёт зависимость (parked)" $B "any(x['GUID']==sys.argv[2].replace('-','') for x in d['inbox_parked'])" "$GT"
ok "$B: задачи ещё нет" $B "not any(x['TITLE']=='TS: DEP-исполнитель потерян' for x in d['tasks'])"
ok "$B: запроса ещё не было (меньше минуты ожидания)" $B "not any(x['CODE']=='dependency_requested' for x in d['signals'])"

step "2. Через минуту ожидания $B сам запрашивает пользователя у $A"
echo "пауза 62 с"; sleep 62
OUT=$(work $B 2>&1 || true); echo "$OUT" | grep -E 'signal|request' || true
ok "$B: сигнал dependency_requested «дольше 1 мин»" $B "any(x['CODE']=='dependency_requested' and 'дольше 1 мин' in x['MESSAGE'] for x in d['signals'])"
ok "$A: пользователь в «грязных» (requested)" $A "any(x['ENTITY_TYPE']=='user' and x['REASON']=='requested' for x in d['dirty'])"
# задача отправлена раньше пользователя (меньший seq) и снова parked — повтор после паузы backoff (до 2 мин)
for i in $(seq 24); do
    work $A >/dev/null || true; work $B >/dev/null || true
    [ "$(t $B state | q "any(x['TITLE']=='TS: DEP-исполнитель потерян' for x in d['tasks'])")" = "True" ] && { echo "доехала за $((i*5)) с"; break; }
    sleep 5
done
ok "$B: задача применена после дозагрузки пользователя" $B "any(x['TITLE']=='TS: DEP-исполнитель потерян' for x in d['tasks'])"
ok "$B: исполнитель — пришедший пользователь" $B "any(x['TITLE']=='TS: DEP-исполнитель потерян' and x['RESPONSIBLE']==sys.argv[2] for x in d['tasks'])" "$LOGIN"
ok "$B: parked не осталось" $B "not d['inbox_parked']"

echo
if [ "$FAILS" -eq 0 ]; then echo "ИТОГ: всё OK"; else echo "ИТОГ: FAIL=$FAILS"; exit 1; fi
