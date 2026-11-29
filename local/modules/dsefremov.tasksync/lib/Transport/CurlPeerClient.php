<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Transport;

/**
 * HTTP-клиент второго стенда: подписывает каждый запрос текущим ключом.
 * Эндпоинт — D7-контроллер модуля: /bitrix/services/main/ajax.php?action=dsefremov:tasksync.api.<action>
 */
final class CurlPeerClient implements PeerClient
{
    public const PATH = '/bitrix/services/main/ajax.php?action=dsefremov:tasksync.api.';

    public function __construct(private readonly TransportConfig $config) {}

    public function call(string $action, ?string $body): PeerResponse
    {
        $method = $body === null ? 'GET' : 'POST';
        $path = self::PATH . $action;
        $payload = $body ?? '';
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        foreach (Signer::headers($this->config->signKeyId, $this->config->signSecret(), $method, $path, $payload, time()) as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        $ch = curl_init($this->config->peerUrl . $path);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $this->config->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->config->timeoutSeconds),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_POST => $body !== null,
            CURLOPT_SSL_VERIFYPEER => $this->config->verifyPeerTls,
            CURLOPT_SSL_VERIFYHOST => $this->config->verifyPeerTls ? 2 : 0,
        ];
        if ($this->config->peerCaFile !== null && $this->config->peerCaFile !== '') {
            $options[CURLOPT_CAINFO] = $this->config->peerCaFile;
        }
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $payload;
        }
        curl_setopt_array($ch, $options);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);

        if (!\is_string($response)) {
            return new PeerResponse(0, '', $error !== '' ? $error : 'curl error');
        }

        return new PeerResponse($status, $response, $error !== '' ? $error : null);
    }

    public function download(string $action, array $query, string $destPath, int $maxBytes): PeerResponse
    {
        $path = self::PATH . $action . '&' . http_build_query($query);
        $headers = [];
        foreach (Signer::headers($this->config->signKeyId, $this->config->signSecret(), 'GET', $path, '', time()) as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        $fh = fopen($destPath, 'wb');
        if ($fh === false) {
            return new PeerResponse(0, '', 'не открыть ' . $destPath);
        }
        $ch = curl_init($this->config->peerUrl . $path);
        $tooLarge = false;
        $options = [
            // поток прямо в файл: содержимое не держится в памяти (ADR-022)
            CURLOPT_FILE => $fh,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => max(300, $this->config->timeoutSeconds),
            CURLOPT_CONNECTTIMEOUT => min(10, $this->config->timeoutSeconds),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => $this->config->verifyPeerTls,
            CURLOPT_SSL_VERIFYHOST => $this->config->verifyPeerTls ? 2 : 0,
            CURLOPT_NOPROGRESS => false,
            // обрыв, если пир отдаёт больше лимита (Content-Length может не быть)
            CURLOPT_XFERINFOFUNCTION => static function ($c, int $dlTotal, int $dl) use ($maxBytes, &$tooLarge): int {
                $tooLarge = $dl > $maxBytes || $dlTotal > $maxBytes;

                return $tooLarge ? 1 : 0;
            },
        ];
        if ($this->config->peerCaFile !== null && $this->config->peerCaFile !== '') {
            $options[CURLOPT_CAINFO] = $this->config->peerCaFile;
        }
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        fclose($fh);

        if ($tooLarge) {
            return new PeerResponse(413, '', 'больше лимита ' . $maxBytes . ' байт');
        }

        return $ok === false ? new PeerResponse(0, '', $error !== '' ? $error : 'curl error') : new PeerResponse($status, '');
    }
}
