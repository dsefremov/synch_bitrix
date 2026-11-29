<?php

// Значения по умолчанию для настроек модуля (COption / Bitrix\Main\Config\Option).
// Узел, пир, ключи HMAC и список IP сюда НЕ кладутся: они в .settings_extra.php
// портала (см. .settings_extra.php.example в корне репозитория).
$dsefremov_tasksync_default_option = [
    'max_file_size_mb' => '100',
    'outbox_batch_size' => '50',
    'retry_max_attempts' => '15',
    // образцовый обработчик-заглушка stub_note (#19): только для тестовых стендов
    'enable_stub_handler' => 'N',
];
