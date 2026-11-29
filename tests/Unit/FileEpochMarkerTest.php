<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Sync\FileEpochMarker;
use PHPUnit\Framework\TestCase;

final class FileEpochMarkerTest extends TestCase
{
    public function testWriteReadClearAndBrokenFileIsIgnored(): void
    {
        $dir = sys_get_temp_dir() . '/tasksync-epoch-' . bin2hex(random_bytes(4));
        $path = $dir . '/sub/epoch.json';
        $m = new FileEpochMarker($path);
        self::assertNull($m->read(), 'метки ещё нет');
        $m->write(['epoch' => 42, 'out_seq' => 7]);
        self::assertSame(['epoch' => 42, 'out_seq' => 7], $m->read(), 'каталог создан при первой записи');
        file_put_contents($path, '{oops');
        self::assertNull($m->read(), 'битый файл — как нет метки');
        $m->clear();
        self::assertFileDoesNotExist($path, 'удаление модуля и сброс стенда стирают метку — новая установка не выглядит восстановлением');
        $m->clear(); // повтор безопасен
        @rmdir($dir . '/sub');
        @rmdir($dir);
    }
}
