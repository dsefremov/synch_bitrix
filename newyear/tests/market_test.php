<?php

declare(strict_types=1);

/**
 * Юнит-проверки подготовки к Маркету (1.2.0) без ядра Битрикс:
 * установщик, требования, публичные ассеты, апдейтер, языковые файлы en/ru, кодировка и совместимость с PHP 8.2.
 *   php newyear/tests/market_test.php
 */

namespace {
    $root = dirname(__DIR__) . '/local/modules/efremoz.newyear';
    require $root . '/lib/Assets.php';
    require $root . '/lib/Requirements.php';

    use Efremoz\Newyear\Assets;
    use Efremoz\Newyear\Requirements;

    $fail = 0;
    $total = 0;
    $check = static function (string $name, $actual, $expected) use (&$fail, &$total): void {
        $total++;
        if ($actual !== $expected) {
            $fail++;
            fwrite(STDERR, "FAIL {$name}: ожидалось " . var_export($expected, true) . ', получено ' . var_export($actual, true) . "\n");
        }
    };

    /** @return list<string> */
    $files = static function (string $dir): array {
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $out[] = substr($f->getPathname(), strlen($dir) + 1);
            }
        }
        sort($out);

        return $out;
    };
    $rm = static function (string $dir) use (&$rm): void {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $n) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            is_dir("$dir/$n") ? $rm("$dir/$n") : unlink("$dir/$n");
        }
        rmdir($dir);
    };

    $all = $files($root);

    // ---------- установщик ----------
    $idx = (string) file_get_contents($root . '/install/index.php');
    $check('PARTNER_NAME = efremoz', (bool) preg_match('/\$this->PARTNER_NAME = "efremoz";/', $idx), true);
    $check('PARTNER_URI = https://efremoz.com', (bool) preg_match('~\$this->PARTNER_URI = "https://efremoz\.com";~', $idx), true);
    $check('класс установщика efremoz_newyear', str_contains($idx, 'class efremoz_newyear extends CModule'), true);
    $check('конструктор __construct, не PHP4-стиль', str_contains($idx, 'public function __construct()'), true);
    $check('ID модуля не изменён', str_contains($idx, "public \$MODULE_ID = 'efremoz.newyear';"), true);
    $check('установщик проверяет требования', str_contains($idx, 'Requirements::unmet(PHP_VERSION_ID'), true);
    $check('установщик берёт путь копии из Assets::PUBLIC_DIR', substr_count($idx, 'Assets::PUBLIC_DIR') >= 2 && !str_contains($idx, "'/local/js/efremoz.newyear'"), true);
    $check('источник ассетов — каталог рядом с установщиком (не зависит от /bitrix или /local)', str_contains($idx, "__DIR__ . '/../assets'"), true);
    $check('нет правок init.php', (bool) preg_match('/init\.php/', $idx), false);

    // версия: двойные кавычки (урок «Структура полной сборки»), версия не 0
    $ver = (string) file_get_contents($root . '/install/version.php');
    $check('version.php: VERSION 1.2.0 в двойных кавычках', (bool) preg_match('/"VERSION"\s*=>\s*"1\.2\.0"/', $ver), true);
    $check('version.php: дата в формате YYYY-MM-DD HH:MM:SS', (bool) preg_match('/"VERSION_DATE"\s*=>\s*"\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}"/', $ver), true);
    $arModuleVersion = [];
    include $root . '/install/version.php';
    $check('version.php выполняется', $arModuleVersion['VERSION'] ?? null, '1.2.0');

    // ---------- требования ----------
    $check('MIN_PHP_ID соответствует MIN_PHP', Requirements::MIN_PHP_ID, 80200);
    $check('MIN_PHP = 8.2.0', Requirements::MIN_PHP, '8.2.0');
    $check('MIN_MAIN = 22.100.0', Requirements::MIN_MAIN, '22.100.0');
    $cases = [
        [80200, '22.100.0', []],
        [80304, '26.1200.0', []],
        [80500, '99.0.0', []],
        [80199, '26.1200.0', ['PHP']],
        [70400, '26.1200.0', ['PHP']],
        [80300, '22.99.9', ['MAIN']],
        [80300, '21.900.100', ['MAIN']],
        [80300, '14.9.4', ['MAIN']],
        [80100, '20.0.0', ['PHP', 'MAIN']],
        [80300, '', []],
    ];
    foreach ($cases as [$php, $main, $exp]) {
        $check("Requirements::unmet({$php}, '{$main}')", Requirements::unmet($php, $main), $exp);
    }
    // сообщения для обоих кодов есть в ru и en
    $mess = static function (string $file): array {
        $MESS = [];
        include $file;

        return $MESS;
    };
    foreach (['ru', 'en'] as $lng) {
        $m = $mess($root . "/install/lang/{$lng}/index.php");
        foreach (['PHP', 'MAIN'] as $code) {
            $check("install/lang/{$lng}: сообщение INSTALL_ERR_{$code}", isset($m['EFREMOZ_NEWYEAR_INSTALL_ERR_' . $code]) && $m['EFREMOZ_NEWYEAR_INSTALL_ERR_' . $code] !== '', true);
        }
        $d = $m['EFREMOZ_NEWYEAR_MODULE_DESCRIPTION'] ?? '';
        $check("install/lang/{$lng}: в описании модуля указаны PHP 8.2, main 22.100.0 и PostgreSQL", str_contains($d, '8.2') && str_contains($d, '22.100.0') && str_contains($d, 'PostgreSQL'), true);
    }

    // ---------- публичные ассеты ----------
    $check('Assets::PUBLIC_DIR', Assets::PUBLIC_DIR, '/local/js/efremoz.newyear');
    $check('Assets::FILES', Assets::FILES, ['newyear.css', 'newyear.js']);
    $check('Assets::sourceDir = assets рядом с lib', realpath(Assets::sourceDir()), realpath($root . '/assets'));
    $tmp = sys_get_temp_dir() . '/ny_market_' . getmypid();
    $rm($tmp);
    mkdir($tmp . '/src', 0777, true);
    mkdir($tmp . '/site' . Assets::PUBLIC_DIR, 0777, true);
    foreach (Assets::FILES as $f) {
        file_put_contents($tmp . '/src/' . $f, "A:$f");
    }
    $check('нет публичной копии → не актуальна', Assets::isPublicCopyActual($tmp . '/site', $tmp . '/src'), false);
    foreach (Assets::FILES as $f) {
        file_put_contents($tmp . '/site' . Assets::PUBLIC_DIR . '/' . $f, "A:$f");
    }
    $check('копия совпадает → актуальна', Assets::isPublicCopyActual($tmp . '/site', $tmp . '/src'), true);
    $check('DOCUMENT_ROOT с завершающим / допустим', Assets::isPublicCopyActual($tmp . '/site/', $tmp . '/src'), true);
    file_put_contents($tmp . '/site' . Assets::PUBLIC_DIR . '/newyear.js', 'OLD');
    $check('старый JS → не актуальна', Assets::isPublicCopyActual($tmp . '/site', $tmp . '/src'), false);
    unlink($tmp . '/site' . Assets::PUBLIC_DIR . '/newyear.css');
    file_put_contents($tmp . '/site' . Assets::PUBLIC_DIR . '/newyear.js', 'A:newyear.js');
    $check('нет CSS → не актуальна', Assets::isPublicCopyActual($tmp . '/site', $tmp . '/src'), false);
    $check('реальные assets модуля на месте', is_file($root . '/assets/newyear.js') && is_file($root . '/assets/newyear.css'), true);

    $eh = (string) file_get_contents($root . '/lib/EventHandler.php');
    $check('EventHandler берёт путь из Assets::PUBLIC_DIR', str_contains($eh, '$base = Assets::PUBLIC_DIR') && !str_contains($eh, "'/local/js/'"), true);
    $inc = (string) file_get_contents($root . '/include.php');
    $check('автозагрузка: Assets и Requirements', str_contains($inc, "'lib/Assets.php'") && str_contains($inc, "'lib/Requirements.php'"), true);

    // ---------- апдейтер ----------
    final class CUpdater
    {
        /** @var list<array{0:string,1:string}> */
        public array $calls = [];

        public function CopyFiles(string $from, string $to): bool
        {
            $this->calls[] = [$from, $to];

            return true;
        }
    }
    $GLOBALS['__installed'] = true;
    function IsModuleInstalled(string $id): bool
    {
        return $id === 'efremoz.newyear' && $GLOBALS['__installed'] === true;
    }
    $runUpdater = static function (string $docRoot, ?object $updater) use ($root): array {
        $_SERVER['DOCUMENT_ROOT'] = $docRoot;
        $errorMessage = '';
        (static function () use ($root, $updater, &$errorMessage): void {
            include $root . '/install/updater.php';
        })();

        return [$updater->calls ?? null, $errorMessage];
    };
    mkdir($tmp . '/clean', 0777, true);
    $GLOBALS['__installed'] = true;
    [$calls, $err] = $runUpdater($tmp . '/clean', new CUpdater());
    $check('апдейтер: ассеты из пакета → /local/js/efremoz.newyear', $calls, [['assets', Assets::PUBLIC_DIR]]);
    $check('апдейтер: без ошибки', $err, '');
    mkdir($tmp . '/withlocal/local/modules/efremoz.newyear', 0777, true);
    [$calls, $err] = $runUpdater($tmp . '/withlocal', new CUpdater());
    $check('апдейтер: модуль в /local/modules обновляется целиком', $calls, [['assets', Assets::PUBLIC_DIR], ['', '/local/modules/efremoz.newyear']]);
    $GLOBALS['__installed'] = false;
    [$calls, $err] = $runUpdater($tmp . '/withlocal', new CUpdater());
    $check('апдейтер: модуль не установлен → ничего не копирует', [$calls, $err], [[], '']);
    $GLOBALS['__installed'] = true;
    [$calls, $err] = $runUpdater($tmp . '/clean', null);
    $check('апдейтер: запуск не из системы обновлений ($updater нет) → тихий выход', $err, '');
    $up = (string) file_get_contents($root . '/install/updater.php');
    $upCode = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $up); // без комментариев
    $check('апдейтер: путь совпадает с Assets::PUBLIC_DIR', str_contains($up, "'" . Assets::PUBLIC_DIR . "'"), true);
    $check('апдейтер не использует классы модуля (их нет на хите обновления)', (bool) preg_match('/Efremoz\\\\|Loader::|include_once|require/', $upCode), false);
    $check('апдейтер: не пишет файлы сам и не трогает БД', (bool) preg_match('/file_put_contents|fopen|unlink|rmdir|\\$DB|Option::|CopyDirFiles/', $upCode), false);
    $rm($tmp);

    // ---------- языковые файлы en/ru ----------
    $pairs = 0;
    foreach ($all as $f) {
        if (!preg_match('#^(install/)?lang/ru/(.+)$#', $f, $mm)) {
            continue;
        }
        $en = str_replace('/ru/', '/en/', $f);
        $check("есть английская пара для {$f}", is_file($root . '/' . $en), true);
        if (!is_file($root . '/' . $en)) {
            continue;
        }
        $pairs++;
        $ru = $mess($root . '/' . $f);
        $e = $mess($root . '/' . $en);
        $check("{$en}: те же ключи, что в ru", array_keys($e) === array_keys($ru) || (array_diff(array_keys($ru), array_keys($e)) === [] && array_diff(array_keys($e), array_keys($ru)) === []), true);
        $check("{$en}: нет пустых значений", in_array('', array_map('trim', $e), true), false);
        $check("{$en}: нет кириллицы", (bool) preg_match('/\p{Cyrillic}/u', (string) file_get_contents($root . '/' . $en)), false);
        $check("{$f}: есть кириллица", (bool) preg_match('/\p{Cyrillic}/u', (string) file_get_contents($root . '/' . $f)), true);
        // плейсхолдеры (#TZ#, #NOW#, #STATE#) одинаковы
        foreach ($ru as $k => $v) {
            preg_match_all('/#[A-Z]+#/', (string) $v, $a);
            preg_match_all('/#[A-Z]+#/', (string) ($e[$k] ?? ''), $b);
            if ($a[0] !== $b[0]) {
                $check("{$en}: плейсхолдеры {$k}", $b[0], $a[0]);
            }
        }
    }
    $check('пар языковых файлов ru/en', $pairs, 4);

    // ---------- кодировка и состав ----------
    $bad = [];
    foreach ($all as $f) {
        $c = (string) file_get_contents($root . '/' . $f);
        if (str_starts_with($c, "\xEF\xBB\xBF") || str_contains($c, "\r") || !mb_check_encoding($c, 'UTF-8')) {
            $bad[] = $f;
        }
    }
    $check('все файлы модуля: UTF-8 без BOM, LF', $bad, []);
    $check('в модуле нет тестов, README, node_modules', preg_grep('#(^|/)(tests?|node_modules)/|\.md$#i', $all), []);
    $check('обязательные файлы Маркета', array_values(array_intersect(['install/index.php', 'install/version.php', 'include.php'], $all)), ['install/index.php', 'install/version.php', 'include.php']);

    // ---------- совместимость: нет SQL, PHP 8.2 ----------
    $sql = [];
    foreach ($all as $f) {
        if (!str_ends_with($f, '.php') || str_starts_with($f, 'lang/') || str_starts_with($f, 'install/lang/')) {
            continue;
        }
        $c = (string) file_get_contents($root . '/' . $f);
        // вызовы БД и SQL-слова в коде (не в комментариях и строках сообщений)
        $code = (string) preg_replace('~/\*.*?\*/|//[^\n]*|#[^\n]*~s', '', $c);
        if (preg_match('/\$DB\b|\bConnection\b|getConnection|->query\(|->queryExecute|->Query\(|\b(SELECT|INSERT INTO|UPDATE\s+b_|DELETE FROM|CREATE TABLE|DROP TABLE)\b|DataManager|runSqlBatch|RunSQLBatch/', $code)) {
            $sql[] = $f;
        }
    }
    $check('нет SQL и обращений к БД (кроме Option) → совместимо с PostgreSQL', $sql, []);
    $check('нет install/db и install/sql', preg_grep('#^install/(db|sql)/#', $all), []);

    // Синтаксис 8.3/8.4 и новые функции: настоящая проверка на PHP 8.2 — tools/check-php82.sh (php -l и тесты в php:8.2-cli).
    $new = [];
    foreach ($all as $f) {
        if (str_ends_with($f, '.php') && preg_match('/\b(json_validate|mb_str_pad|mb_trim|mb_ltrim|mb_rtrim|array_find|array_find_key|array_any|array_all|str_increment|str_decrement|mb_ucfirst|mb_lcfirst|bcdivmod)\s*\(|#\[\\\\?Override\]/', (string) file_get_contents($root . '/' . $f))) {
            $new[] = $f;
        }
    }
    $check('нет функций и атрибутов PHP 8.3/8.4', $new, []);

    // ---------- пакеты Маркета: исходники обновления ----------
    $updDir = dirname(__DIR__) . '/market/updates/1.2.0';
    $desc = (string) file_get_contents($updDir . '/description.ru');
    preg_match_all('~</?\s*([a-zA-Z0-9]+)[^>]*>~', $desc, $tags);
    $check('description.ru: только допустимые теги', array_values(array_diff(array_unique(array_map('strtolower', $tags[1])), ['b', 'i', 'u', 'li', 'ul', 'span', 'br'])), []);
    $check('description.ru: совместимость указана (PHP 8.2, main, PostgreSQL, редакции)', str_contains($desc, 'PHP 8.2') && str_contains($desc, 'main 22.100.0') && str_contains($desc, 'PostgreSQL') && str_contains($desc, 'Управление сайтом') && str_contains($desc, 'Битрикс24'), true);
    $check('description.ru: UTF-8 без BOM', !str_starts_with($desc, "\xEF\xBB\xBF") && mb_check_encoding($desc, 'UTF-8') && !str_contains($desc, "\r"), true);
    $check('version_control.txt: main,22.100.0', trim((string) file_get_contents($updDir . '/version_control.txt')), 'main,' . Requirements::MIN_MAIN);

    echo $fail === 0 ? "OK: {$total} проверок\n" : "ПРОВАЛЕНО: {$fail} из {$total}\n";
    exit($fail === 0 ? 0 : 1);
}
