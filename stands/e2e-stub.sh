#!/usr/bin/env bash
# Сквозная проверка ядра на двух стендах сущностью stub_note (#13–#19). Вывод — журнал проверки.
#   DOCKER="sudo docker" stands/e2e-stub.sh 2>&1 | tee e2e.log
# Требует: модуль установлен на обоих стендах, stands/pair.sh выполнен.
set -euo pipefail
cd "$(dirname "$0")"
DOCKER=${DOCKER:-docker}; export DOCKER
A=b24a; B=b24b
step() { echo; echo "=== $(date +%H:%M:%S) $*"; }
st() { ./stub.sh "$@"; }
q() { python3 -c "import json,sys; d=json.load(sys.stdin); print(eval(sys.argv[1]))" "$@"; }
notes() { st "$1" state | q "[(n['TITLE'], n['BODY'], n['TAGS']) for n in d['notes']]"; }
outbox() { st "$1" state | q "[(o['SEQ'], o['OP'], o['STATUS'], o['ATTEMPTS']) for o in d['outbox']]"; }
work() { ./worker.sh "$1" "${@:2}"; }

step "0. Чистое состояние, заглушка включена; фоновый воркер cron на время сценария снят (иначе он сам доставит)"
for s in $A $B; do
    $DOCKER exec -u root ${s}_cron rm -f /etc/periodic/1min/tasksync /etc/periodic/1min/tasksync-reconcile /etc/periodic/1min/bitrix-agents
    while $DOCKER exec ${s}_cron pgrep -f 'cli/(worker|reconcile).php|php_interface/cron_events.php' >/dev/null; do sleep 2; done
done
trap './cron.sh $A $B >/dev/null' EXIT
for s in $A $B; do st $s reset >/dev/null; done
for s in $A $B; do st $s state | q "(d['node'], len(d['notes']), len(d['outbox']), len(d['inbox']))"; done

step "1. Создание на $A → доставка на $B (#14, #15)"
GUID=$(st $A add '{"title":"Сервер для стенда","body":"заказать до пятницы","tags":["infra","q4"]}' | q "d['guid']")
echo "GUID=$GUID"
echo "outbox $A до воркера: $(outbox $A)"
work $A
echo "notes $B: $(notes $B)"
st $B state | q "[(r['GUID'], r['ORIGIN_NODE'], r['STATE']) for r in d['registry']]"
echo "outbox $B (эха нет — пусто): $(outbox $B)"

step "2. Эхо: повторное событие на $B без правки гасится по хешу (#17)"
st $B echo "{\"guid\":\"$GUID\"}" | q "d['recorder']"
echo "outbox $B: $(outbox $B)"

step "3. Правка на $B → доставка на $A; обратно на $B ничего не уходит (#17)"
st $B update "{\"guid\":\"$GUID\",\"fields\":{\"BODY\":\"заказать до четверга\"}}" >/dev/null
work $B
echo "notes $A: $(notes $A)"
echo "outbox $A (после применения новых записей нет): $(outbox $A)"
work $A

step "4. Сжатие: три правки на $A → одна отправка текущего состояния (#15)"
for t in "v1" "v2" "v3"; do st $A update "{\"guid\":\"$GUID\",\"fields\":{\"TITLE\":\"Сервер $t\"}}" >/dev/null; done
echo "outbox $A до воркера: $(outbox $A)"
work $A
echo "outbox $A: $(outbox $A)"
echo "notes $B: $(notes $B)"

step "5. Параллельные правки одного поля: побеждает позднейший HLC, проигравшее — в журнал (#18)"
st $A update "{\"guid\":\"$GUID\",\"fields\":{\"TITLE\":\"Правка на A\"}}" >/dev/null
sleep 1
st $B update "{\"guid\":\"$GUID\",\"fields\":{\"TITLE\":\"Правка на B (позже)\",\"TAGS\":[\"infra\",\"q4\",\"срочно\"]}}" >/dev/null
work $A; work $B
echo "notes $A: $(notes $A)"
echo "notes $B: $(notes $B)"
for s in $A $B; do echo "conflicts $s: $(st $s state | q "[(c['FIELD'], c['RULE_CODE'], c['LOSER_VALUE']) for c in d['conflicts']]")"; done

step "6. Сеть до $B недоступна: запись не теряется, уходит после восстановления (#15)"
$DOCKER stop b24b_nginx >/dev/null
G2=$(st $A add '{"title":"Пока сеть лежит","body":"","tags":[]}' | q "d['guid']")
work $A || true
echo "outbox $A: $(outbox $A)"
st $A state | q "[o['LAST_ERROR'] for o in d['outbox'] if o['STATUS']=='pending']"
$DOCKER start b24b_nginx >/dev/null
echo "сеть восстановлена; пауза 30 с ±20 % до повтора"
sleep 37
work $A
echo "outbox $A: $(outbox $A)"
echo "notes $B: $(notes $B)"

step "7. Повторная доставка того же event_id (потерян ответ): дубля нет (#17)"
st $A replay '{"seq":1}' | q "[(o['SEQ'], o['STATUS']) for o in d['outbox'] if str(o['SEQ'])=='1']"
work $A
st $B state | q "[(i['SEQ'], i['STATUS']) for i in d['inbox']]"
echo "notes $B (заметок по-прежнему 2): $(notes $B)"

step "8. Удаление на $A против более поздней правки на $B: удаление побеждает (#18)"
st $A delete "{\"guid\":\"$G2\"}" >/dev/null
sleep 1
st $B update "{\"guid\":\"$G2\",\"fields\":{\"BODY\":\"поздняя правка на B\"}}" >/dev/null
work $A; work $B
echo "notes $A: $(notes $A)"
echo "notes $B: $(notes $B)"
for s in $A $B; do echo "registry $s: $(st $s state | q "[(r['GUID'][:8], r['STATE'], r['HLC_DELETED']) for r in d['registry']]")"; done
for s in $A $B; do echo "conflicts $s: $(st $s state | q "[(c['FIELD'], c['RULE_CODE'], c['LOSER_VALUE']) for c in d['conflicts'] if c['RULE_CODE']=='delete_wins']")"; done

step "9. hello в обе стороны и водяные знаки (#15)"
work $A --hello; work $B --hello
for s in $A $B; do echo "cursors $s: $(st $s state | q "{c['NAME']: c['VALUE'] for c in d['cursors'] if not c['NAME'].startswith('last_')}")"; done

step "10. Ротация ключа HMAC без простоя (#16): ${KEY_OLD:=k1} → ${KEY_NEW:=k2}"
./pair.sh $A $B "$KEY_OLD" >/dev/null
SIGN_KEY=$KEY_OLD ./pair.sh $A $B "$KEY_NEW"
G3=$(st $A add '{"title":"ротация: шаг 1 (подпись старым ключом)"}' | q "d['guid']"); work $A
./pair.sh $A $B "$KEY_NEW"
st $B update "{\"guid\":\"$G3\",\"fields\":{\"BODY\":\"шаг 2: подпись новым ключом, старый ещё принимается\"}}" >/dev/null; work $B
PAIR_DROP=$KEY_OLD ./pair.sh $A $B "$KEY_NEW"
st $A update "{\"guid\":\"$G3\",\"fields\":{\"TITLE\":\"ротация: шаг 3 (старый ключ удалён)\"}}" >/dev/null; work $A
echo "notes $A: $(notes $A)"
echo "notes $B: $(notes $B)"

step "11. Восстановление из корзины: restore со своей меткой снимает надгробие на $B (ADR-011)"
st $A delete "{\"guid\":\"$G3\"}" >/dev/null; work $A
echo "registry $B: $(st $B state | q "[(r['STATE'], r['HLC_DELETED'], r['HLC_RESTORED']) for r in d['registry'] if r['GUID']==sys.argv[2].replace('-','')]" "$G3")"
st $A restore "{\"guid\":\"$G3\"}" | q "d['restored']"
echo "outbox $A: $(outbox $A | tail -c 120)"
work $A
echo "registry $B: $(st $B state | q "[(r['STATE'], r['HLC_DELETED'], r['HLC_RESTORED']) for r in d['registry'] if r['GUID']==sys.argv[2].replace('-','')]" "$G3")"
echo "notes $B: $(notes $B)"
echo "правка без restore после нового удаления игнорируется — см. шаг 8 (delete_wins в журнале)"

step "12. dead в середине потока не блокирует следующие seq: gap (ADR-012)"
$DOCKER stop b24b_nginx >/dev/null
G4=$(st $A add '{"title":"не доедет (dead)"}' | q "d['guid']")
work $A || true
st $A dead | q "d['dead']"
$DOCKER start b24b_nginx >/dev/null; sleep 2
G5=$(st $A add '{"title":"после dead"}' | q "d['guid']")
work $A
echo "outbox $A: $(st $A state | q "[(o['SEQ'], o['STATUS'], o['GAP_STATE']) for o in d['outbox'][-2:]]")"
echo "cursors: $A out_seq=$(st $A state | q "{c['NAME']: c['VALUE'] for c in d['cursors']}['out_seq']"), $B applied_seq=$(st $B state | q "{c['NAME']: c['VALUE'] for c in d['cursors']}['applied_seq:b24a']")"
echo "notes $B: $(notes $B)"
echo "dirty $B: $(st $B state | q "[(x['GUID'][:8], x['REASON']) for x in d['dirty']]")  (G4=${G4:0:8})"
echo "dirty $A: $(st $A state | q "[(x['GUID'][:8], x['REASON']) for x in d['dirty']]")"
for s in $A $B; do echo "signals $s: $(st $s state | q "[(x['CODE'], x['MESSAGE'][:90]) for x in d['signals'] if x['CODE'] in ('gap_received','outbox_dead')]")"; done

step "13. primary_node не совпадает: синхронизация не начинается, сигнал на обоих (ADR-013)"
PRIMARY_OVERRIDE_FOR=$B PRIMARY_OVERRIDE=$B ./pair.sh $A $B "$KEY_NEW" | sed 's/ключи:.*//'
G6=$(st $A add '{"title":"при несовпадении primary_node"}' | q "d['guid']")
work $A --hello || true
st $B caps | q "(d['peer_capabilities']['http'], d['peer_capabilities']['body'].get('primary_node'))"
echo "notes $B (новой нет): $(notes $B)"
for s in $A $B; do echo "signals $s: $(st $s state | q "[x['MESSAGE'][:110] for x in d['signals'] if x['CODE']=='primary_node_mismatch']")"; done
./pair.sh $A $B "$KEY_NEW" >/dev/null
work $A --hello
echo "после исправления настроек notes $B: $(notes $B)"

step "14. Пульс воркера: нет пульса > 5 мин — сигнал (ADR-014)"
st $A heartbeat_age '{"seconds":400}' >/dev/null
work $B --hello   # подписанный hello с $B — $A проверяет пульс в эндпоинте
echo "signals $A: $(st $A state | q "[x['MESSAGE'] for x in d['signals'] if x['CODE']=='worker_heartbeat_missing']")"

step "14a. Теги — множество: параллельные «добавить»/«убрать» на обоих стендах сливаются (ARCH 3.3, ADR-015)"
GS=$(st $A add '{"title":"множество тегов","tags":["infra","q4"]}' | q "d['guid']"); work $A
st $A update "{\"guid\":\"$GS\",\"fields\":{\"TAGS\":[\"infra\",\"q4\",\"срочно\"]}}" >/dev/null  # A: +срочно
sleep 1
st $B update "{\"guid\":\"$GS\",\"fields\":{\"TAGS\":[\"infra\",\"b-тег\"]}}" >/dev/null           # B позже: +b-тег, −q4
work $A; work $B; work $A
for s in $A $B; do echo "tags $s: $(st $s state | q "[sorted(n['TAGS']) for n in d['notes'] if n['TITLE']=='множество тегов']")"; done
echo "set_state $B: $(st $B state | q "[(x['ELEM'], x['PRESENT']) for x in d['sets'] if x['GUID']==sys.argv[2].replace('-','')]" "$GS")"
echo "при LWW списка победил бы список $B без «срочно»; конфликтов set_element нет — элементы разные:"
for s in $A $B; do echo "conflicts $s: $(st $s state | q "[c['RULE_CODE'] for c in d['conflicts'] if c['RULE_CODE']=='set_element']")"; done

step "15. Итог: очереди пусты (кроме имитированного dead), состояние совпадает"
for s in $A $B; do echo "$s outbox: $(st $s state | q "sorted(set(o['STATUS'] for o in d['outbox']))")"; done
# теги — множество: порядок элементов не значим (ADR-015)
norm() { python3 -c "import sys,ast; print(sorted((t[0], t[1], sorted(t[2])) for t in ast.literal_eval(sys.stdin.read()) if t[0]!=sys.argv[1]))" "$1"; }
FAILS=0
# итоговые проверки — строка «ИТОГ», как в других e2e (журнал выше — для разбора)
if [ "$(st $A state | q "set(o['STATUS'] for o in d['outbox']) <= {'sent', 'dead'}")" = "True" ]; then echo "OK: $A: в outbox только sent и имитированный dead"; else echo "FAIL: $A: в outbox необработанные"; FAILS=$((FAILS+1)); fi
if [ "$(st $B state | q "set(o['STATUS'] for o in d['outbox']) <= {'sent'}")" = "True" ]; then echo "OK: $B: в outbox только sent"; else echo "FAIL: $B: в outbox необработанные"; FAILS=$((FAILS+1)); fi
if diff <(notes $A | norm 'не доедет (dead)') <(notes $B | norm '-'); then echo "OK: заметки на $A и $B совпадают (dead-заметка не доехала — она в списке dirty)"; else echo "FAIL: заметки различаются"; FAILS=$((FAILS+1)); fi
echo
if [ "$FAILS" -eq 0 ]; then echo "ИТОГ: все проверки OK"; else echo "ИТОГ: FAIL=$FAILS"; exit 1; fi
