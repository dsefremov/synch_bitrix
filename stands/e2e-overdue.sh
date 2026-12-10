#!/usr/bin/env bash
# Приёмка #33–34, п. 4: просрочка на обоих стендах. Порог «почти просрочена» tasks 26.1100 — deadlineTimeLimit 24 ч
# (Counter\Agent::add): срок ближе 24 ч при установке — агент expiredSoon не ставится, будет только «просрочена» в срок;
# срок дальше 24 ч — «почти просрочена» за 24 ч до срока. Поэтому две задачи с каждого стенда: срок через ~150 с
# («просрочена», без «почти») и через 24 ч + ~150 с («почти просрочена» через ~150 с). Агенты ядра (cron_events.php)
# каждого стенда сами пишут сообщения в чат задачи и считают счётчики; синхронизация их не переносит и не задваивает.
#   DOCKER="sudo docker" stands/e2e-overdue.sh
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
sync() { for i in 1 2; do work $A >/dev/null; work $B >/dev/null; done; }
FAILS=0
check() { if [ "$2" = "True" ]; then echo "OK: $1"; else echo "FAIL: $1 ($2)"; FAILS=$((FAILS+1)); fi; }
TMP=$(mktemp -d); trap 'rm -rf "$TMP"; ./cron.sh $A $B >/dev/null' EXIT

step "0. Чистое состояние; воркер модуля из cron снят (синхронизация — вручную), агенты ядра (bitrix-agents) — в cron"
for s in $A $B; do
    $DOCKER exec -u root ${s}_cron rm -f /etc/periodic/1min/tasksync /etc/periodic/1min/tasksync-reconcile
    $DOCKER exec ${s}_cron test -f /etc/periodic/1min/bitrix-agents || { echo "FAIL: на $s нет cron bitrix-agents"; exit 1; }
    while $DOCKER exec ${s}_cron pgrep -f 'cli/(worker|reconcile).php' >/dev/null; do sleep 2; done
done
for s in $A $B; do t $s reset | q "(d['node'], len(d['tasks']))"; done
work $A --hello >/dev/null; work $B --hello >/dev/null
declare -A M
for s in $A $B; do M[$s]=$(t $s im_since '{"since":0}' | q "d['max_id']"); done

step "1. Задачи: срок через ~150 с и через 24 ч + ~150 с; с $A и с $B"
DL=$(date -u -d '+150 seconds' +%Y-%m-%dT%H:%M:%SZ); DL24=$(date -u -d '+1 day +150 seconds' +%Y-%m-%dT%H:%M:%SZ); echo "сроки: $DL и $DL24 (UTC)"
t $A user_add '{"login":"ts_od_author","email":"ts_od_author@corp.test"}' >/dev/null
t $A user_add '{"login":"ts_od_resp","email":"ts_od_resp@corp.test"}' >/dev/null
sync
declare -A GS
for s in $A $B; do
    GS[$s]=$(t $s task_add "{\"title\":\"TS: просрочка с $s\",\"created_by\":\"ts_od_author\",\"responsible\":\"ts_od_resp\",\"deadline\":\"$DL\",\"as\":\"ts_od_author\"}" | q "d['guid']")
    GS[$s-24]=$(t $s task_add "{\"title\":\"TS: почти просрочена с $s\",\"created_by\":\"ts_od_author\",\"responsible\":\"ts_od_resp\",\"deadline\":\"$DL24\",\"as\":\"ts_od_author\"}" | q "d['guid']")
    sync
done
for s in $A $B; do echo "$s: $(t $s state | q "[(x['TITLE'], x['DEADLINE'], x['RESPONSIBLE']) for x in d['tasks']]")"; done

step "2. Ждём «почти просрочена» и «просрочена» (агенты ядра раз в минуту), синхронизация каждые ~20 с"
end=$(( $(date -d "$DL" +%s) + 240 ))
while [ "$(date +%s)" -lt "$end" ]; do
    sync
    done_all=1
    for s in $A $B; do
        t $s im_since "{\"since\":${M[$s]}}" > $TMP/$s.json
        n=$(python3 -c "import json,sys; d=json.load(open(sys.argv[1])); print(sum(1 for m in d['chat'] if m['AUTHOR']=='system' and 'просрочена' in m['TEXT']))" $TMP/$s.json)
        [ "$n" -ge 4 ] || done_all=0
    done
    echo "  $(date +%H:%M:%S) просроченных сообщений: $A $(python3 -c "import json; d=json.load(open('$TMP/$A.json')); print(sum(1 for m in d['chat'] if 'просрочена' in m['TEXT']))"), $B $(python3 -c "import json; d=json.load(open('$TMP/$B.json')); print(sum(1 for m in d['chat'] if 'просрочена' in m['TEXT']))")"
    [ "$done_all" = 1 ] && [ "$(date +%s)" -gt $(( $(date -d "$DL" +%s) + 90 )) ] && break
    sleep 20
done
sync; sleep 5
for s in $A $B; do t $s im_since "{\"since\":${M[$s]}}" > $TMP/$s.json; done

step "3. Итог по стендам"
for s in $A $B; do
    echo "$s:"
    python3 -c "
import json,sys; d=json.load(open(sys.argv[1]))
for b in d['bell']:
    if b['MODULE']=='tasks': print('  колокольчик', b['TO'], '← от', b['FROM'], '|', b['TEXT'][:100])
for m in d['chat']: print('  чат', (m['TASK'] or '')[:8], 'модуль' if m['SYNCED'] else 'свой  ', m['AUTHOR'], '|', m['TEXT'][:120])" $TMP/$s.json
    for k in $A $B; do
        check "$s: задача со сроком через 150 с (с $k) — одно «просрочена», «почти» нет (срок ближе 24 ч), своё" "$(python3 -c "
import json,sys; d=json.load(open(sys.argv[1])); c=[m for m in d['chat'] if m['TASK']==sys.argv[2]]
soon=[m for m in c if 'почти просрочена' in m['TEXT']]; over=[m for m in c if 'просрочена' in m['TEXT'] and 'почти' not in m['TEXT']]
print(len(soon)==0 and len(over)==1 and not any(m['SYNCED'] for m in over))" $TMP/$s.json "${GS[$k]}")"
        check "$s: задача со сроком через 24 ч + 150 с (с $k) — одно «почти просрочена», своё" "$(python3 -c "
import json,sys; d=json.load(open(sys.argv[1])); c=[m for m in d['chat'] if m['TASK']==sys.argv[2]]
soon=[m for m in c if 'почти просрочена' in m['TEXT']]; over=[m for m in c if 'просрочена' in m['TEXT'] and 'почти' not in m['TEXT']]
print(len(soon)==1 and len(over)==0 and not any(m['SYNCED'] for m in soon))" $TMP/$s.json "${GS[$k-24]}")"
    done
    check "$s: колокольчики — только о создании задач (о просрочке колокольчика нет)" "$(python3 -c "import json,sys; d=json.load(open(sys.argv[1])); print(all('Создал задачу' in b['TEXT'] for b in d['bell'] if b['MODULE']=='tasks'))" $TMP/$s.json)"
    echo "  счётчики $s: $(t $s counters '{"logins":["ts_od_resp","ts_od_author"]}' | q "d['counters']")"
    check "$s: у ответственного 2 просроченные (по одной на задачу, без задвоения)" "$(t $s counters '{"logins":["ts_od_resp"]}' | q "int(d['counters']['ts_od_resp'].get('my_expired', 0))==2")"
    check "$s: агентов просрочки — по одному на задачу (expiredSoon сменился на expired у задач «24 ч»)" "$(t $s agents_expired | q "sorted(d['agents'].values())==['expired','expired']")"
done
step "4. Очереди"
for s in $A $B; do
    check "$s: outbox без failed/dead, inbox без ошибок" "$(t $s state | q "not any(o['STATUS'] in ('failed','dead','retry','pending') for o in d['outbox']) and not any(i['STATUS'] not in ('applied','conflict') for i in d['inbox'])")"
done
echo; echo "ИТОГ e2e-overdue: FAILS=$FAILS"
[ "$FAILS" -eq 0 ]
