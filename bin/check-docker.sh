#!/usr/bin/env bash
# Все проверки CI локально одной командой, без PHP на хосте: тот же образ PHP 8.4.28, что на стендах
# (quay.io/bitrix24/php, в нём есть zip), + composer в контейнере.
#   bin/check-docker.sh            # composer install + validate + lint + cs + phpstan + phpunit
# С PHP 8.4 и composer на хосте то же самое: composer install && composer check
set -euo pipefail
cd "$(dirname "$0")/.."
DOCKER=${DOCKER:-docker}
$DOCKER run --rm -u "$(id -u):$(id -g)" -e HOME=/tmp -e COMPOSER_HOME=/tmp/composer-home \
    -v "$PWD":/app -w /app --entrypoint sh quay.io/bitrix24/php:8.4.28-fpm-v1-alpine -c '
        set -e
        php -r "copy(\"https://getcomposer.org/installer\", \"/tmp/composer-setup.php\");"
        php /tmp/composer-setup.php --quiet --install-dir=/tmp --filename=composer
        php -v | head -1
        /tmp/composer install --no-interaction --no-progress --prefer-dist
        /tmp/composer check'
