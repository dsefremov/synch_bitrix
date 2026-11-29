<?php

// Значения по умолчанию для настроек модуля (COption / Bitrix\Main\Config\Option).
// Секреты (общий ключ HMAC пары, адрес второго стенда) сюда НЕ кладутся: они в .settings_extra.php
// портала (см. .settings_extra.php.example в корне репозитория).
$dsefremov_tasksync_default_option = [
    'node_id' => '',
    'max_file_size_mb' => '100',
    'outbox_batch_size' => '50',
    'retry_max_attempts' => '20',
];
