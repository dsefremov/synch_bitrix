<?php

/**
 * Апдейтер модуля efremoz.newyear для системы обновлений 1С-Битрикс (обновление через Маркет).
 *
 * В пакете обновления этот файл лежит в корне как updater.php (его копирует скрипт сборки
 * newyear/tools/build_marketplace.py); здесь он хранится как исходник.
 *
 * Условия запуска (курс «Маркетплейс Bitrix Framework», урок «Обновления модулей»):
 *  - апдейтер выполняется ДО копирования файлов обновления в каталог модуля и без нового кода модуля,
 *    поэтому классы модуля здесь недоступны, копируем файлы из каталога обновления через $updater->CopyFiles();
 *  - обновление ставится на все модули лицензии, установлен модуль или нет, поэтому сначала проверяем установку;
 *  - обновление может запускаться повторно, поэтому копирование идемпотентно (перезапись теми же файлами).
 *
 * Что делает: перекладывает JS и CSS в публичный каталог /local/js/efremoz.newyear (каталог модуля закрыт от
 * прямых запросов, а Маркет кладёт партнёрский модуль в /bitrix/modules, не в /local). Если модуль ещё и лежит
 * в /local/modules (ручная установка), его копия тоже обновляется, иначе ядро продолжит грузить старый код из /local.
 * Путь /local/js/efremoz.newyear должен совпадать с Efremoz\Newyear\Assets::PUBLIC_DIR (проверяет tests/market_test.php).
 *
 * Переменные из контекста запуска: $updater (CUpdater), $errorMessage (непустая строка отменяет обновление).
 *
 * @var CUpdater $updater
 * @var string $errorMessage
 */

if (!isset($updater) || !is_object($updater)) {
    return; // файл открыт не системой обновлений
}

if (!IsModuleInstalled('efremoz.newyear')) {
    return; // модуль не установлен: публичных файлов нет и создавать их не нужно
}

if (PHP_VERSION_ID < 80200) {
    $errorMessage = 'efremoz.newyear 1.2.0: нужен PHP 8.2 или новее.';

    return;
}

// 1. JS и CSS из пакета обновления → публичный каталог
$updater->CopyFiles('assets', '/local/js/efremoz.newyear');

// 2. модуль, установленный вручную в /local/modules, обновляем целиком (в /bitrix/modules его обновит сама система)
if (is_dir($_SERVER['DOCUMENT_ROOT'] . '/local/modules/efremoz.newyear')) {
    $updater->CopyFiles('', '/local/modules/efremoz.newyear');
}
