#!/bin/sh
# Пакет установки модуля (.last_version.tar.gz): ровно каталог local/modules/dsefremov.tasksync из коммита.
# prototypes/, stands/, tests/, docs/ в пакет не входят (проверка — ModuleLayoutTest и список ниже).
# Использование: bin/package.sh [<коммит>] [<файл>]   (по умолчанию HEAD и /tmp/dsefremov.tasksync.last_version.tar.gz)
set -eu
REV=${1:-HEAD}
OUT=${2:-/tmp/dsefremov.tasksync.last_version.tar.gz}
cd "$(dirname "$0")/.."
git archive --format=tar.gz --prefix=.last_version/ -o "$OUT" "$REV:local/modules/dsefremov.tasksync"
if tar tzf "$OUT" | grep -E '(^|/)(prototypes|stands|tests)(/|$)|/p[0-9]{2}_[^/]*\.php$'; then
    echo "в пакете лишнее (см. выше)" >&2
    exit 1
fi
echo "$OUT: $(tar tzf "$OUT" | grep -vc '/$') файлов"
