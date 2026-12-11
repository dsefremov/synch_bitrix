#!/bin/sh
# Проверка на минимальной поддерживаемой версии PHP 8.2: php -l всех PHP-файлов модуля и юнит-тесты в контейнере php:8.2-cli-alpine.
# Использование: newyear/tools/check-php82.sh   (нужен docker; образ скачивается один раз)
set -e
cd "$(dirname "$0")/../.."
docker run --rm -v "$PWD":/app:ro -w /app php:8.2-cli-alpine sh -c '
php -v | head -1
find newyear/local/modules newyear/tests -name "*.php" | sort | while read f; do php -l "$f" >/dev/null || { echo "ОШИБКА: $f"; exit 1; }; done
echo "php -l: все файлы разбираются на PHP 8.2"
php newyear/tests/period_test.php
php newyear/tests/settings_test.php
php newyear/tests/market_test.php
'
