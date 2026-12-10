#!/usr/bin/env bash
# Приёмка #33–34: закрытая невидимая группа (VISIBLE=N, OPENED=N) и задача вне группы — после синхронизации на обоих
# стендах задачу видят только её участники и члены группы, посторонний — ни в списке, ни по прямой ссылке; затем то же
# в сторону b→a. Участники и роли группы, VISIBLE/OPENED — по GUID в обе стороны (ADR-033). Ответственный — не член
# группы (ARCH 3.12.7: видит ли он задачу без членства).
#   DOCKER="sudo docker" SHOTS=/путь stands/e2e-private-group.sh — SHOTS: снимки страниц глазами постороннего (headless)
set -euo pipefail
cd "$(dirname "$0")"
DOCKER=${DOCKER:-docker}; export DOCKER
A=b24a; B=b24b
declare -A PORT=([b24a]=8588 [b24b]=8688)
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
# access <стенд> <guid> <логин> → "read list member"
access() { t "$1" access "{\"guid\":\"$2\",\"login\":\"$3\"}" | q "' '.join(str(d['access'][k]) for k in ('read','list','member_of_group'))"; }
sees() { local st=$1 g=$2 l=$3 want=$4 got; got=$(access "$st" "$g" "$l"); check "$st: $l $( [ "$want" = 1 ] && echo видит || echo 'не видит') задачу ${g:0:8} (read list member: $got)" "$(python3 -c "import sys; r,l,m=sys.argv[1].split(); print((r=='True' and l=='True') if sys.argv[2]=='1' else (r=='False' and l=='False'))" "$got" "$want")"; }
G="[x for x in d['groups'] if x['NAME']==sys.argv[2]][0]"
secret() { # пароль постороннего: файл 0600 на стенде, значение не печатается
    local f=/workspace/b24-stands/$1/.bx-outsider-password
    (umask 077; python3 -c "import secrets; print(secrets.token_urlsafe(18)+'Aa1!')" > "$f"); echo "$f"
}

step "0. Чистое состояние; фоновый воркер cron снят на время сценария"
for s in $A $B; do
    $DOCKER exec -u root ${s}_cron rm -f /etc/periodic/1min/tasksync /etc/periodic/1min/tasksync-reconcile /etc/periodic/1min/bitrix-agents
    while $DOCKER exec ${s}_cron pgrep -f 'cli/(worker|reconcile).php|php_interface/cron_events.php' >/dev/null; do sleep 2; done
done
trap './cron.sh $A $B >/dev/null' EXIT
for s in $A $B; do t $s reset | q "(d['node'], len(d['tasks']))"; done
work $A --hello >/dev/null; work $B --hello >/dev/null
for l in ts_owner ts_resp ts_aud ts_mem ts_solo; do t $A user_add "{\"login\":\"$l\",\"email\":\"$l@corp.test\"}" >/dev/null; done
# посторонний есть на обоих стендах сам по себе (не участник ничего) — с паролем для входа в браузере
for s in $A $B; do STUB_SECRET=$(cat "$(secret $s)") t $s user_add '{"login":"ts_out","email":"ts_out@corp.test","name":"Посторонний","employee":true}' >/dev/null; done

step "1. a→b: закрытая невидимая группа с задачей (автор, ответственный не член группы, наблюдатель) и задача вне группы"
t $A group_add '{"name":"TS Закрытая","owner":"ts_owner","visible":false,"opened":false,"members":{"ts_mem":"K"}}' >/dev/null
T1=$(t $A task_add '{"title":"TS: секрет группы","created_by":"ts_owner","responsible":"ts_resp","auditors":["ts_aud"],"group":"TS Закрытая"}' | q "d['guid']")
T2=$(t $A task_add '{"title":"TS: личная вне группы","created_by":"ts_solo","responsible":"ts_solo"}' | q "d['guid']")
sync
echo "группа $A: $(t $A state | q "($G['VISIBLE'],$G['OPENED'],$G['OWNER'],$G['MEMBERS'])" 'TS Закрытая')"
echo "группа $B: $(t $B state | q "($G['VISIBLE'],$G['OPENED'],$G['OWNER'],$G['MEMBERS'])" 'TS Закрытая')"
check "$B: группа невидимая и закрытая, владелец и участники как на $A" "$(t $B state | q "($G['VISIBLE'],$G['OPENED'],$G['OWNER'],$G['MEMBERS'])==('N','N','ts_owner',{'ts_mem':'K','ts_owner':'A'})" 'TS Закрытая')"
for s in $A $B; do
    for l in ts_owner ts_resp ts_aud ts_mem; do sees $s "$T1" $l 1; done
    sees $s "$T1" ts_out 0; sees $s "$T1" ts_solo 0
    sees $s "$T2" ts_solo 1; sees $s "$T2" ts_out 0; sees $s "$T2" ts_mem 0
done
check "ARCH 3.12.7: ответственный не член группы на обоих стендах и видит задачу" "$(python3 -c "import sys; print(all(x.split()==['True','True','False'] for x in sys.argv[1:]))" "$(access $A "$T1" ts_resp)" "$(access $B "$T1" ts_resp)")"

if [ -n "${SHOTS:-}" ]; then
    step "1a. Снимки глазами постороннего (ts_out): список задач и прямые ссылки"
    mkdir -p "$SHOTS"
    for s in $A $B; do
        st=$(t $s state); out=$(echo "$st" | q "[u['ID'] for u in d['users'] if u['LOGIN']=='ts_out'][0]")
        id1=$(echo "$st" | q "[x['ID'] for x in d['tasks'] if x['GUID']==sys.argv[2]][0]" "$T1"); id2=$(echo "$st" | q "[x['ID'] for x in d['tasks'] if x['GUID']==sys.argv[2]][0]" "$T2")
        gid=$(echo "$st" | q "$G['ID']" 'TS Закрытая')
        for v in "list|/company/personal/user/$out/tasks/" "task-group|/company/personal/user/$out/tasks/task/view/$id1/" "task-solo|/company/personal/user/$out/tasks/task/view/$id2/" "group|/workgroups/group/$gid/"; do
            LOGIN=ts_out PASSFILE=/workspace/b24-stands/$s/.bx-outsider-password TEXT=300 node /workspace/b24-sync-shots/shot-as.js $s ${PORT[$s]} "$SHOTS/$s-outsider-${v%%|*}.png" "${v#*|}" 6000 2>&1 | sed 's/^/  /'
        done
    done
fi

step "2. b→a: закрытая группа и задачи созданы на $B"
for l in ts_bowner ts_bmem; do t $B user_add "{\"login\":\"$l\",\"email\":\"$l@corp.test\"}" >/dev/null; done
t $B group_add '{"name":"TS Закрытая Б","owner":"ts_bowner","visible":false,"opened":false,"members":{"ts_bmem":"E"}}' >/dev/null
T3=$(t $B task_add '{"title":"TS: секрет группы Б","created_by":"ts_bowner","responsible":"ts_resp","auditors":["ts_aud"],"group":"TS Закрытая Б"}' | q "d['guid']")
T4=$(t $B task_add '{"title":"TS: личная вне группы Б","created_by":"ts_bmem","responsible":"ts_bmem"}' | q "d['guid']")
sync
check "$A: группа Б невидимая и закрытая, модератор ts_bmem" "$(t $A state | q "($G['VISIBLE'],$G['OPENED'],$G['OWNER'],$G['MEMBERS'])==('N','N','ts_bowner',{'ts_bmem':'E','ts_bowner':'A'})" 'TS Закрытая Б')"
for s in $A $B; do
    for l in ts_bowner ts_resp ts_aud ts_bmem; do sees $s "$T3" $l 1; done
    sees $s "$T3" ts_out 0; sees $s "$T3" ts_mem 0
    sees $s "$T4" ts_bmem 1; sees $s "$T4" ts_out 0
done

step "3. Участники: на $B ts_mem исключён и ts_out добавлен, на $A параллельно ts_aud — модератор"
t $B group_member '{"name":"TS Закрытая","login":"ts_mem","role":null,"as":"ts_owner"}' >/dev/null
t $B group_member '{"name":"TS Закрытая","login":"ts_out","role":"K","as":"ts_owner"}' >/dev/null
t $A group_member '{"name":"TS Закрытая","login":"ts_aud","role":"E","as":"ts_owner"}' >/dev/null
sync
for s in $A $B; do
    echo "группа $s: $(t $s state | q "$G['MEMBERS']" 'TS Закрытая')"
    check "$s: участники слились (ts_mem убран, ts_out добавлен, ts_aud модератор)" "$(t $s state | q "$G['MEMBERS']=={'ts_aud':'E','ts_out':'K','ts_owner':'A'}" 'TS Закрытая')"
    sees $s "$T1" ts_out 1; sees $s "$T1" ts_mem 0
done
step "3a. Смена роли на $A: ts_out — модератор, ts_aud — обратно участник"
t $A group_member '{"name":"TS Закрытая","login":"ts_out","role":"E","as":"ts_owner"}' >/dev/null
t $A group_member '{"name":"TS Закрытая","login":"ts_aud","role":"K","as":"ts_owner"}' >/dev/null
sync
check "$B: роли как на $A" "$(t $B state | q "$G['MEMBERS']=={'ts_aud':'K','ts_out':'E','ts_owner':'A'}" 'TS Закрытая')"

step "4. VISIBLE/OPENED: на $B группа стала видимой, на $A — открытой"
t $B group_update '{"name":"TS Закрытая","fields":{"VISIBLE":true},"as":"ts_owner"}' >/dev/null; sync
t $A group_update '{"name":"TS Закрытая","fields":{"OPENED":true},"as":"ts_owner"}' >/dev/null; sync
for s in $A $B; do check "$s: VISIBLE=Y, OPENED=Y" "$(t $s state | q "($G['VISIBLE'],$G['OPENED'])==('Y','Y')" 'TS Закрытая')"; done
t $A group_update '{"name":"TS Закрытая","fields":{"VISIBLE":false,"OPENED":false},"as":"ts_owner"}' >/dev/null; sync
for s in $A $B; do check "$s: обратно VISIBLE=N, OPENED=N" "$(t $s state | q "($G['VISIBLE'],$G['OPENED'])==('N','N')" 'TS Закрытая')"; done

step "5. Очереди и журналы"
for s in $A $B; do
    check "$s: outbox без failed/dead, inbox без ошибок" "$(t $s state | q "not any(o['STATUS'] in ('failed','dead','retry','pending') for o in d['outbox']) and not any(i['STATUS'] not in ('applied','conflict') for i in d['inbox'])")"
    echo "$s конфликты групп: $(t $s state | q "[c for c in d['conflicts'] if c['ENTITY_TYPE']=='group']")"
done
echo; echo "ИТОГ e2e-private-group: FAILS=$FAILS"
[ "$FAILS" -eq 0 ]
