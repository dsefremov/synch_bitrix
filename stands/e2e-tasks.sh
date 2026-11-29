#!/usr/bin/env bash
# Сквозная проверка этапа 3 на двух стендах: пользователи и группы (#20), задачи и UF (#21), корзина (#22),
# множества соисполнителей/наблюдателей/тегов (ADR-015), псевдонимы GUID (ADR-017), автор изменения (ADR-018),
# waiting_dep (ADR-019), регрессия PR #37. Действия — штатным API портала (задачи через ClassicTaskGateway модуля,
# CUser, CSocNetGroup, Recyclebin), события модуля пишут outbox так же, как из интерфейса.
#   DOCKER="sudo docker" stands/e2e-tasks.sh 2>&1 | tee e2e-tasks.log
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
task() { t "$1" state | q "[{k: x[k] for k in ('TITLE','DESCRIPTION','STATUS','DEADLINE','CREATED_BY','RESPONSIBLE','ACCOMPLICES','AUDITORS','TAGS','GROUP','PARENT')} for x in d['tasks'] if x['GUID']==sys.argv[2]]" "$2"; }
outbox() { t "$1" state | q "[(o['SEQ'], o['ENTITY_TYPE'], o['OP'], o['STATUS']) for o in d['outbox']]"; }
FAILS=0
. ./e2e-lib.sh
# ok "что проверяем" <стенд> "<выражение python над d (state)>" [аргументы] — проверка с итогом OK/FAIL
ok() { local what=$1 st=$2 expr=$3; shift 3; if [ "$(t "$st" state | q "bool($expr)" "$@")" = "True" ]; then echo "OK: $what"; else echo "FAIL: $what"; FAILS=$((FAILS+1)); fi; }

step "0. Чистое состояние; фоновый воркер cron снят на время сценария"
for s in $A $B; do
    $DOCKER exec -u root ${s}_cron rm -f /etc/periodic/1min/tasksync /etc/periodic/1min/tasksync-reconcile /etc/periodic/1min/bitrix-agents
    while $DOCKER exec ${s}_cron pgrep -f 'cli/(worker|reconcile).php|php_interface/cron_events.php' >/dev/null; do sleep 2; done
done
trap './cron.sh $A $B >/dev/null; t $B limit "{\"value\":100}" >/dev/null' EXIT
if [ "${E2E_NO_RESET:-}" = 1 ]; then
    # этап 5, п. 7б: прогон сразу после штатной установки модуля (stands/e2e-tasks-after-install.sh), без reset
    for s in $A $B; do t $s state | q "(d['node'], len(d['tasks']), d['bin'], [u['LOGIN'] for u in d['users']], len(d['registry']))"; done
    for s in $A $B; do
        [ "$(t $s state | q "len(d['tasks']) == 0 and len(d['registry']) == 0")" = True ] || { echo "STOP: $s не чистый после установки"; echo "ИТОГ: стоп — стенд не чистый"; exit 3; }
    done
else
    for s in $A $B; do t $s reset | q "(d['node'], len(d['tasks']), d['bin'], [u['LOGIN'] for u in d['users']])"; done
fi
work $A --hello >/dev/null; work $B --hello >/dev/null
for s in $A $B; do  # регрессия этапа 4: Logout в ActingUser удваивал обработчики onRegenerateSessionId — приём пачки зависал
    P=$(t $s acting_probe); echo "acting_probe $s: $P"
    if [ "$(echo "$P" | q "d['after'] <= d['before'] + 2 and d['current'] == 0")" = "True" ]; then echo "OK: $s: смена пользователя без роста обработчиков сессии"; else echo "FAIL: $s: обработчики сессии растут"; FAILS=$((FAILS+1)); fi
done

step "1a. ADR-017: admin есть на обоих стендах, оба поставили задачи до первой синхронизации"
GA0=$(newtask $A '{"title":"TS: задача A до синхронизации"}')
GB0=$(newtask $B '{"title":"TS: задача B до синхронизации"}')
ADMIN_B0=$(t $B state | q "[u['GUID'] for u in d['users'] if u['LOGIN']=='admin'][0]")
[ "$ADMIN_B0" != None ] || { echo "STOP: admin на $B без GUID после task_add — сценарий прерван"; echo "ИТОГ: стоп — нет GUID admin на $B"; exit 3; }
echo "локальный GUID admin на $B до синхронизации: $ADMIN_B0"

step "1. Пользователи и группы: на $B часть уже есть (XML_ID, email, логин admin, название группы)"
t $A user_add '{"login":"ts_ivan","email":"ivan@corp.test","xml_id":"emp-7","name":"Иван"}' >/dev/null
t $A user_add '{"login":"ts_petr","email":"petr@corp.test","name":"Пётр"}' >/dev/null
t $A user_add '{"login":"ts_olga","email":"olga@corp.test","name":"Ольга","active":false}' >/dev/null
t $A user_add '{"login":"ts_anna","email":"anna@corp.test","name":"Анна"}' >/dev/null
t $B user_add '{"login":"ts_i.ivanov","email":"ivanov@other.test","xml_id":"emp-7","name":"Иван (B)"}' >/dev/null
t $B user_add '{"login":"ts_petr.s","email":"PETR@corp.test","name":"Пётр (B)"}' >/dev/null
t $A group_add '{"name":"TS Инфраструктура"}' >/dev/null
t $A group_add '{"name":"TS Новая","description":"только на A","owner":"ts_anna"}' >/dev/null
t $B group_add '{"name":"TS Инфраструктура","description":"своя на B"}' >/dev/null
for s in $A $B; do echo "users $s: $(t $s state | q "[u['LOGIN'] for u in d['users']]")"; done

step "2. Задача на $A → $B: ссылки по GUID, сопоставление и автосоздание (#20, #21)"
G1=$(newtask $A '{"title":"TS: сервер для стенда","description":"заказать до пятницы","responsible":"ts_ivan","accomplices":["ts_petr"],"auditors":["ts_olga","ts_anna"],"tags":["infra","q4"],"group":"TS Инфраструктура","deadline":"2026-12-04T15:00:00+00:00"}')
echo "GUID=$G1"
echo "outbox $A (зависимости раньше задачи): $(outbox $A)"
work $A
echo "task $A: $(task $A $G1)"
echo "task $B: $(task $B $G1)"
echo "users $B: $(t $B state | q "[(u['LOGIN'], u['ACTIVE'], u['EMAIL'], u['UF_DEPARTMENT']) for u in d['users']]")"
echo "groups $B: $(t $B state | q "[(g['NAME'], g['DESCRIPTION']) for g in d['groups'] if g['NAME'].startswith('TS ')]")"
echo "inbox $B: $(t $B state | q "[(i['SEQ'], i['ENTITY_TYPE'], i['STATUS'], json.loads(i['RESULT']).get('action')) for i in d['inbox']]")"
echo "GUID пользователей совпадают: $(diff <(t $A state | q "sorted((u['LOGIN'].replace('ts_i.ivanov','ts_ivan'), u['GUID']) for u in d['users'] if u['GUID'])") <(t $B state | q "sorted((u['LOGIN'].replace('ts_i.ivanov','ts_ivan').replace('ts_petr.s','ts_petr'), u['GUID']) for u in d['users'] if u['GUID'])") >/dev/null && echo да || echo НЕТ)"
echo "outbox $B (эха нет — пусто): $(outbox $B)"
ADMIN_A=$(t $A state | q "[u['GUID'] for u in d['users'] if u['LOGIN']=='admin'][0]")
ok "ADR-017: admin на $B получил канонический GUID стенда $A" $B "[u['GUID'] for u in d['users'] if u['LOGIN']=='admin'][0]==sys.argv[2]" "$ADMIN_A"
ok "ADR-017: прежний GUID admin на $B — псевдоним канонического" $B "any(a['ALIAS']==sys.argv[2].replace('-','') and a['GUID']==sys.argv[3].replace('-','') for a in d['aliases'])" "$ADMIN_B0" "$ADMIN_A"
ok "ADR-017: сигнал guid_alias уровня info, guid_collision нет" $B "any(x['CODE']=='guid_alias' and x['LEVEL']=='info' for x in d['signals']) and not any(x['CODE']=='guid_collision' for x in d['signals'])"
ok "ADR-017: дубль admin не создан" $B "[u['LOGIN'] for u in d['users']].count('admin')==1 and not any(u['LOGIN'].startswith('admin') and u['LOGIN']!='admin' for u in d['users'])"
t $B state | q "[(x['CODE'], x['LEVEL'], x['MESSAGE']) for x in d['signals'] if x['CODE']=='guid_alias']"

step "3. Подзадача: родитель по GUID (#21)"
G2=$(newtask $A '{"title":"TS: подзадача — стойка","responsible":"ts_anna","parent":"TS: сервер для стенда"}')
work $A
echo "task $B: $(task $B $G2)"

step "4. Правка на $B → $A, обратно ничего (#21, #17)"
t $B task_update "{\"guid\":\"$G1\",\"fields\":{\"DESCRIPTION\":\"заказать до четверга\",\"STATUS\":3}}" >/dev/null
work $B
echo "task $A: $(task $A $G1)"
echo "outbox $A (только свои): $(outbox $A)"

step "5. Параллельные правки: заголовок — LWW с журналом; теги и наблюдатели — слияние множеств (ADR-015)"
t $A task_update "{\"guid\":\"$G1\",\"fields\":{\"TITLE\":\"TS: сервер (A)\",\"TAGS\":[\"infra\",\"q4\",\"срочно\"],\"AUDITORS\":[\"ts_olga\",\"ts_anna\",\"ts_petr\"]}}" >/dev/null
sleep 1
t $B task_update "{\"guid\":\"$G1\",\"fields\":{\"TITLE\":\"TS: сервер (B, позже)\",\"TAGS\":[\"infra\",\"b-тег\"],\"AUDITORS\":[\"ts_olga\"]}}" >/dev/null
work $A; work $B; work $A
echo "task $A: $(task $A $G1)"
echo "task $B: $(task $B $G1)"
for s in $A $B; do echo "conflicts $s: $(t $s state | q "[(c['FIELD'], c['RULE_CODE'], c['LOSER_VALUE'][:60]) for c in d['conflicts']]")"; done

step "6. Удаление на $A → в корзину на $B; восстановление из корзины на $A → на $B (#22, ADR-011)"
t $A task_delete "{\"guid\":\"$G2\"}" >/dev/null
work $A
echo "$B: задача есть: $(t $B state | q "any(x['GUID']==sys.argv[2] for x in d['tasks'])" "$G2"), корзина: $(t $B state | q "d['bin']"), реестр: $(t $B state | q "[r['STATE'] for r in d['registry'] if r['GUID']==sys.argv[2].replace('-','')]" "$G2")"
t $A task_restore "{\"guid\":\"$G2\"}" | q "('restored', d['restored'])"
echo "outbox $A: $(outbox $A | tail -c 80)"
work $A
echo "$B после restore: $(task $B $G2), корзина: $(t $B state | q "d['bin']"), реестр: $(t $B state | q "[r['STATE'] for r in d['registry'] if r['GUID']==sys.argv[2].replace('-','')]" "$G2")"

step "7. Удаление против параллельной правки: удаление побеждает, правка — в журнал (#22)"
t $B task_update "{\"guid\":\"$G2\",\"fields\":{\"TITLE\":\"TS: правка B, пока A удаляет\"}}" >/dev/null
t $A task_delete "{\"guid\":\"$G2\"}" >/dev/null
work $A; work $B; work $A
for s in $A $B; do echo "$s: задача есть: $(t $s state | q "any(x['GUID']==sys.argv[2] for x in d['tasks'])" "$G2"), корзина: $(t $s state | q "d['bin']"), delete_wins: $(t $s state | q "[(c['FIELD']) for c in d['conflicts'] if c['RULE_CODE']=='delete_wins']")"; done
echo "второе удаление после restore применено (не принято за дубль op_key): $(t $B state | q "[(i['SEQ'], i['STATUS'], json.loads(i['RESULT']).get('reason') or json.loads(i['RESULT']).get('action')) for i in d['inbox']][-2:]")"
for s in $A $B; do ok "регрессия PR #37 (delete → restore → delete): задача в корзине на $s" $s "not any(x['GUID']==sys.argv[2] for x in d['tasks']) and any(r['GUID']==sys.argv[2].replace('-','') and r['STATE']=='deleted' for r in d['registry']) and len(d['bin'])>0" "$G2"; done

step "8. Лимит автосоздания (#20): на $B лимит 1 (уже созданы ts_olga и ts_anna) — новый пользователь не создаётся, сигнал"
t $B limit '{"value":1}' >/dev/null
t $A user_add '{"login":"ts_new","email":"new@corp.test","name":"Новый"}' >/dev/null
G3=$(newtask $A '{"title":"TS: с новым исполнителем","responsible":"ts_new"}')
work $A || true
echo "users $B: $(t $B state | q "[u['LOGIN'] for u in d['users']]")"
echo "inbox $B: $(t $B state | q "[(i['SEQ'], i['ENTITY_TYPE'], i['STATUS']) for i in d['inbox']][-2:]")"
echo "signals $B: $(t $B state | q "[(x['CODE'], x['MESSAGE']) for x in d['signals'] if x['CODE']=='autocreate_limit']")"
ok "ADR-019: пользователь и задача ждут (waiting_dep) без расхода попыток" $A "[(o['ENTITY_TYPE'], o['ATTEMPTS']) for o in d['outbox'] if o['STATUS']=='waiting_dep']==[('user','0'),('task','0')]"
ok "ADR-019: сигнал waiting_dep у отправителя" $A "any(x['CODE']=='waiting_dep' for x in d['signals'])"
work $A >/dev/null
ok "ADR-019: повтор раньше часа не идёт (попыток 0, статус прежний)" $A "[(o['STATUS'], o['ATTEMPTS']) for o in d['outbox'] if o['ENTITY_TYPE'] in ('user','task')][-2:]==[('waiting_dep','0'),('waiting_dep','0')]"

step "8b. На $B подняли лимит — deps_epoch в hello, $A перепроверяет сразу (ADR-019)"
t $B limit '{"value":5}' >/dev/null
work $B --hello
work $A --hello
ok "ADR-019: задача дошла после подъёма лимита" $B "any(x['GUID']==sys.argv[2] and x['RESPONSIBLE']=='ts_new' for x in d['tasks'])" "$G3"
ok "ADR-019: ожидающих и dead нет" $A "not any(o['STATUS'] in ('waiting_dep','dead','failed') for o in d['outbox'])"

step "9. Итог: задачи совпадают, очереди"
cmp_tasks() { t "$1" state | q "sorted((x['TITLE'], x['STATUS'], x['RESPONSIBLE'].replace('ts_i.ivanov','ts_ivan'), [a.replace('ts_petr.s','ts_petr') for a in x['ACCOMPLICES']], [a.replace('ts_petr.s','ts_petr') for a in x['AUDITORS']], x['TAGS'], x['GROUP'], x['PARENT']) for x in d['tasks'])"; }
work $B >/dev/null; work $A >/dev/null
if diff <(cmp_tasks $A) <(cmp_tasks $B); then echo "OK: задачи на $A и $B совпадают: $(cmp_tasks $A)"; else echo "FAIL: задачи различаются"; FAILS=$((FAILS+1)); fi
for s in $A $B; do echo "$s outbox: $(t $s state | q "sorted(set(o['STATUS'] for o in d['outbox']))")"; done

step "10. Регрессия PR #37 и автор изменения (ADR-018): delete → restore → delete от имени ts_ivan"
G4=$(newtask $A '{"title":"TS: удаляет Иван","responsible":"ts_ivan"}')
work $A >/dev/null
t $A task_delete "{\"guid\":\"$G4\",\"as\":\"ts_ivan\"}" >/dev/null; work $A >/dev/null
t $A task_restore "{\"guid\":\"$G4\"}" >/dev/null; work $A >/dev/null
ok "после restore задача снова на $B" $B "any(x['GUID']==sys.argv[2] for x in d['tasks'])" "$G4"
t $A task_delete "{\"guid\":\"$G4\",\"as\":\"ts_ivan\"}" >/dev/null; work $A >/dev/null
for s in $A $B; do ok "delete → restore → delete: в корзине на $s" $s "not any(x['GUID']==sys.argv[2] for x in d['tasks']) and any(r['GUID']==sys.argv[2].replace('-','') and r['STATE']=='deleted' for r in d['registry'])" "$G4"; done
for s in $A $B; do echo "$s корзина (задача → кто удалил): $(t $s state | q "d['bin_owners']")"; done
ok "ADR-018: на $A в корзине удаливший — ts_ivan" $A "d['bin_owners'][-1]['OWNER']=='ts_ivan'"
ok "ADR-018: на $B удаление применено от имени автора (ts_i.ivanov по GUID)" $B "d['bin_owners'][-1]['OWNER']=='ts_i.ivanov'"
for s in $A $B; do ok "ADR-018: «<Без имени>» в корзине $s нет" $s "all(b['OWNER']!='<Без имени>' for b in d['bin_owners'])"; done
echo "G4=$G4"
echo
[ "$FAILS" -eq 0 ] && echo "ИТОГ: все проверки OK" || { echo "ИТОГ: FAIL=$FAILS"; exit 1; }
