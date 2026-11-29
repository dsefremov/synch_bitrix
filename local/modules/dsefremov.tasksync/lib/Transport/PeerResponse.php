<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Transport;

final readonly class PeerResponse
{
    public function __construct(
        public int $status,
        public string $body,
        /** ошибка сети (status = 0) */
        public ?string $error = null,
    ) {}

    /** @return array<mixed>|null */
    public function json(): ?array
    {
        $data = json_decode($this->body, true);

        return \is_array($data) ? $data : null;
    }

    /** Повторять: сеть, 5xx, 429 (ARCH.md 3.4) */
    public function isRetryable(): bool
    {
        return $this->status === 0 || $this->status === 429 || $this->status >= 500;
    }

    /** 401/403 — пауза отправки до исправления ключей/списка IP */
    public function isAuthError(): bool
    {
        return $this->status === 401 || $this->status === 403;
    }
}
