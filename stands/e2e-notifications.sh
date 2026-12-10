#!/usr/bin/env bash
# Приёмка #33–34, п. 3: уведомления tasks 26.1100 при синхронизации, в обе стороны. В 26.1100 (новая карточка)
# колокольчик — только создание, добавление/удаление участника и удаление задачи; срок, статус, комментарий — системные
# сообщения чата задачи, их ядро каждого стенда пишет само (не синхронизируются). Проверяем на стенде-получателе:
# кто получил колокольчик и от чьего имени (b_im_message, чат TYPE=S), без дублей, не от технического пользователя/admin,
# когда автор известен; отдельно — автор без прав на получателе (ADR-018: технический пользователь), правка от admin
# и повтор того же конверта.
#   DOCKER="sudo docker" stands/e2e-notifications.sh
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
mark() { t "$1" im_since '{"since":0}' | q "d['max_id']"; }
TMP=$(mktemp -d); trap 'rm -rf "$TMP"; ./cron.sh $A $B >/dev/null' EXIT
# im <стенд> <метка> <файл> — новые сообщения после метки
im() { t "$1" im_since "{\"since\":$2}" > "$3"; }
# колокольчики задач: [(кому, от кого, событие)]
bells() { python3 -c "
import json,sys; d=json.load(open(sys.argv[1]))
print(sorted((b['TO'],b['FROM'],b['EVENT']) for b in d['bell'] if b['MODULE']=='tasks'))" "$1"; }
show() { python3 -c "
import json,sys; d=json.load(open(sys.argv[1]))
for b in d['bell']:
    if b['MODULE']=='tasks': print('  колокольчик', b['TO'], '← от', b['FROM'], '|', b['EVENT'], '|', b['TEXT'][:110])
for m in d['chat']: print('  чат задачи ', 'модуль' if m['SYNCED'] else 'свой  ', m['AUTHOR'], '|', m['TEXT'][:110])" "$1"; }
same() { python3 -c "import sys; print(sys.argv[1]==sys.argv[2])" "$1" "$2"; }

scenario() { # scenario <источник> <получатель> <суффикс логинов>
    local X=$1 Y=$2 s=$3 mx my G
    step "$X→$Y. Пользователи на $X: автор, ответственный, наблюдатель, новые участники, «призрак» (админ, не участник)"
    for l in author resp aud new new2 new3; do t $X user_add "{\"login\":\"ts_${l}$s\",\"email\":\"ts_${l}$s@corp.test\"}" >/dev/null; done
    t $X user_add "{\"login\":\"ts_ghost$s\",\"email\":\"ts_ghost$s@corp.test\",\"admin\":true}" >/dev/null

    step "$X→$Y 1. Создание (автор ts_author$s, ответственный ts_resp$s, наблюдатель ts_aud$s)"
    mx=$(mark $X); my=$(mark $Y)
    G=$(t $X task_add "{\"title\":\"TS: уведомления $X→$Y\",\"created_by\":\"ts_author$s\",\"responsible\":\"ts_resp$s\",\"auditors\":[\"ts_aud$s\"],\"deadline\":\"$(date -u -d '+2 days' +%Y-%m-%dT%H:00:00Z)\",\"as\":\"ts_author$s\"}" | q "d['guid']")
    sync; im $X $mx $TMP/x1; im $Y $my $TMP/y1
    echo "$X (источник):"; show $TMP/x1; echo "$Y (получатель):"; show $TMP/y1
    check "$Y: колокольчики создания как на $X: $(bells $TMP/y1)" "$(same "$(bells $TMP/y1)" "$(bells $TMP/x1)")"
    check "$Y: ответственный и наблюдатель — по одному, от автора" "$(python3 -c "import sys; print(eval(sys.argv[1]) and sorted((a,b) for a,b,_ in eval(sys.argv[1]))==sorted([('ts_aud$s','ts_author$s'),('ts_resp$s','ts_author$s')]))" "$(bells $TMP/y1)")"

    step "$X→$Y 2. Правки: срок, статус «выполняется» (ответственный), комментарий, ответственный → новый участник"
    mx=$(mark $X); my=$(mark $Y)
    t $X task_update "{\"guid\":\"$G\",\"fields\":{\"DEADLINE\":\"$(date -u -d '+3 days' +%Y-%m-%dT%H:00:00+00:00)\"},\"as\":\"ts_author$s\"}" >/dev/null; sync
    t $X task_update "{\"guid\":\"$G\",\"fields\":{\"STATUS\":3},\"as\":\"ts_resp$s\"}" >/dev/null; sync
    t $X msg_post "{\"guid\":\"$G\",\"text\":\"Комментарий автора $s\",\"as\":\"ts_author$s\"}" >/dev/null; sync
    t $X task_update "{\"guid\":\"$G\",\"fields\":{\"RESPONSIBLE_ID\":\"ts_new$s\"},\"as\":\"ts_author$s\"}" >/dev/null; sync
    im $X $mx $TMP/x2; im $Y $my $TMP/y2
    echo "$X (источник):"; show $TMP/x2; echo "$Y (получатель):"; show $TMP/y2
    check "$Y: колокольчики правок как на $X: $(bells $TMP/y2)" "$(same "$(bells $TMP/y2)" "$(bells $TMP/x2)")"
    check "$Y: колокольчик только новому ответственному, от автора (срок, статус, комментарий — без колокольчика)" "$(python3 -c "import sys; print(sorted((a,b) for a,b,_ in eval(sys.argv[1]))==[('ts_new$s','ts_author$s')])" "$(bells $TMP/y2)")"
    check "$Y: комментарий пришёл модулем от автора, системные сообщения — свои (без метки)" "$(python3 -c "
import json,sys; d=json.load(open(sys.argv[1]))
print(any(m['SYNCED'] and m['AUTHOR']=='ts_author$s' and 'Комментарий автора' in m['TEXT'] for m in d['chat']) and all(not m['SYNCED'] for m in d['chat'] if m['AUTHOR']=='system'))" $TMP/y2)"
    check "$Y: системных сообщений чата столько же, сколько на $X (своё на каждом стенде, без дублей)" "$(python3 -c "
import json,sys; x=json.load(open(sys.argv[1])); y=json.load(open(sys.argv[2]))
print(len([m for m in x['chat'] if m['AUTHOR']=='system'])==len([m for m in y['chat'] if m['AUTHOR']=='system']))" $TMP/x2 $TMP/y2)"

    step "$X→$Y 3. Автор без прав на $Y: «призрак» (админ на $X, на $Y — обычный пользователь, не участник) добавляет наблюдателя ts_new2$s"
    mx=$(mark $X); my=$(mark $Y)
    aud=$(t $X state | q "json.dumps([x for x in [t for t in d['tasks'] if t['GUID']==sys.argv[2]][0]['AUDITORS']])" "$G")
    t $X task_update "{\"guid\":\"$G\",\"fields\":{\"AUDITORS\":$(python3 -c "import json,sys; print(json.dumps(json.loads(sys.argv[1])+['ts_new2$s']))" "$aud")},\"as\":\"ts_ghost$s\"}" >/dev/null; sync
    im $X $mx $TMP/x3; im $Y $my $TMP/y3
    echo "$X (источник):"; show $TMP/x3; echo "$Y (получатель):"; show $TMP/y3
    echo "  ts_ghost$s на $Y: $(t $Y state | q "[u['LOGIN'] for u in d['users'] if u['LOGIN']=='ts_ghost$s']")"
    check "$Y: ts_new2$s получил один колокольчик, остальные — ничего (как на $X)" "$(python3 -c "import sys; print([a for a,_,_ in eval(sys.argv[1])]==['ts_new2$s'] and [a for a,_,_ in eval(sys.argv[2])]==['ts_new2$s'])" "$(bells $TMP/y3)" "$(bells $TMP/x3)")"
    echo "  что видит ts_new2$s на $Y: от $(python3 -c "import json,sys; d=json.load(open(sys.argv[1])); print([(b['FROM'], b['TEXT']) for b in d['bell'] if b['MODULE']=='tasks'])" $TMP/y3)"

    step "$X→$Y 4. Правка от admin (известен на обоих, ADR-017): наблюдатель ts_new3$s; затем повтор того же конверта"
    mx=$(mark $X); my=$(mark $Y)
    aud=$(t $X state | q "json.dumps([x for x in [t for t in d['tasks'] if t['GUID']==sys.argv[2]][0]['AUDITORS']])" "$G")
    t $X task_update "{\"guid\":\"$G\",\"fields\":{\"AUDITORS\":$(python3 -c "import json,sys; print(json.dumps(json.loads(sys.argv[1])+['ts_new3$s']))" "$aud")},\"as\":\"admin\"}" >/dev/null; sync
    im $X $mx $TMP/x4; im $Y $my $TMP/y4
    echo "$Y (получатель):"; show $TMP/y4
    check "$Y: ts_new3$s — один колокольчик от admin, как на $X" "$(python3 -c "import sys; print(sorted((a,b) for a,b,_ in eval(sys.argv[1]))==[('ts_new3$s','admin')] and sys.argv[1]==sys.argv[2])" "$(bells $TMP/y4)" "$(bells $TMP/x4)")"
    my=$(mark $Y)
    t $X outbox_replay "{\"guid\":\"$G\"}" | q "d['replay']" >/dev/null; sync
    im $Y $my $TMP/y5
    check "$Y: повтор конверта — ни колокольчиков, ни сообщений" "$(python3 -c "import json,sys; d=json.load(open(sys.argv[1])); print(d['bell']==[] and d['chat']==[])" $TMP/y5)"
}

step "0. Чистое состояние; фоновый воркер cron снят на время сценария"
for s in $A $B; do
    $DOCKER exec -u root ${s}_cron rm -f /etc/periodic/1min/tasksync /etc/periodic/1min/tasksync-reconcile /etc/periodic/1min/bitrix-agents
    while $DOCKER exec ${s}_cron pgrep -f 'cli/(worker|reconcile).php|php_interface/cron_events.php' >/dev/null; do sleep 2; done
done
for s in $A $B; do t $s reset | q "(d['node'], len(d['tasks']))"; done
work $A --hello >/dev/null; work $B --hello >/dev/null
scenario $A $B a
scenario $B $A b

step "5. Очереди"
for s in $A $B; do
    check "$s: outbox без failed/dead, inbox без ошибок" "$(t $s state | q "not any(o['STATUS'] in ('failed','dead','retry','pending') for o in d['outbox']) and not any(i['STATUS'] not in ('applied','conflict','duplicate','skipped') for i in d['inbox'])")"
done
echo; echo "ИТОГ e2e-notifications: FAILS=$FAILS"
[ "$FAILS" -eq 0 ]
