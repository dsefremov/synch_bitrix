<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Controller;

use Bitrix\Main\HttpResponse;

/**
 * Отдача файла пиру потоком (ADR-022): кусками по 1 МБ прямо в SAPI, содержимое не собирается в память
 * (ни в строку ответа, ни в буфер вывода). Заменяет setContent(file_get_contents()).
 */
final class FileStreamResponse extends HttpResponse
{
    public const CHUNK = 1048576;

    /**
     * @param (\Closure(int, int): void)|null $onSent (отдано байт, пик памяти процесса) — для журнала
     */
    public function __construct(private readonly string $path, private readonly ?\Closure $onSent = null)
    {
        parent::__construct();
        $this->addHeader('Content-Type', 'application/octet-stream');
        $this->addHeader('Content-Length', (string) filesize($path));
    }

    public function flush($text = ''): void
    {
        // ответ отвечает за вывод целиком: буферы портала сбрасываем, иначе файл осел бы в памяти
        while (ob_get_length() !== false) {
            ob_end_clean();
        }
        $this->writeHeaders();
        $sent = 0;
        $fh = fopen($this->path, 'rb');
        if ($fh !== false) {
            while (!feof($fh)) {
                $chunk = fread($fh, self::CHUNK);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                $sent += \strlen($chunk);
                flush();
            }
            fclose($fh);
        }
        if (\function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        if ($this->onSent !== null) {
            ($this->onSent)($sent, memory_get_peak_usage(true));
        }
    }
}
