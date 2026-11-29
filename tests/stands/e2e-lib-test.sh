#!/usr/bin/env bash
# Проверка помощников stands/e2e-lib.sh без стендов: подменённый tasks.sh (t) отдаёт пустой GUID —
# сценарий обязан остановиться сразу (этап 5, п. 7а), а с GUID — вернуть его.
set -uo pipefail
cd "$(dirname "$0")/../../stands"
. ./e2e-lib.sh
FAILS=0
t() { echo "$FAKE_OUT"; }
FAKE_OUT='{"guid":"0b7a3b0e-1111-4c4c-9d9d-123456789abc"}'
G=$(newtask b24a '{"title":"x"}'); rc=$?
[ $rc -eq 0 ] && [ "$G" = "0b7a3b0e-1111-4c4c-9d9d-123456789abc" ] && echo "OK: GUID возвращён" || { echo "FAIL: GUID не возвращён (rc=$rc, $G)"; FAILS=$((FAILS+1)); }
for out in '{"guid":null}' '{"guid":""}' '{}' 'нет пользователя ts_x'; do
    FAKE_OUT=$out
    OUT=$( (set -e; G=$(newtask b24b '{"title":"y"}'); echo "дальше не идём: $G") 2>&1 ); rc=$?
    if [ $rc -ne 0 ] && ! grep -q "дальше не идём" <<<"$OUT" && grep -q "STOP" <<<"$OUT"; then echo "OK: стоп на «$out»"; else echo "FAIL: нет стопа на «$out» (rc=$rc): $OUT"; FAILS=$((FAILS+1)); fi
done
[ $FAILS -eq 0 ] && echo "ИТОГ: все проверки OK" || { echo "ИТОГ: FAIL=$FAILS"; exit 1; }
