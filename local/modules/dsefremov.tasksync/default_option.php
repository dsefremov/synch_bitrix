<?php

// Значения по умолчанию для настроек модуля (COption / Bitrix\Main\Config\Option).
// Узел, пир, ключи HMAC и список IP сюда НЕ кладутся: они в .settings_extra.php
// портала (см. .settings_extra.php.example в корне репозитория).
$dsefremov_tasksync_default_option = [
    // лимит файла (#25, ARCH 3.7): больше — failed с причиной, задача и сообщения без него
    'max_file_size_mb' => '100',
    // технический пользователь синхронизации (ADR-018): от его имени, если автор изменения не известен
    'tech_user_id' => '1',
    'outbox_batch_size' => '50',
    'retry_max_attempts' => '15',
    // образцовый обработчик-заглушка stub_note (#19): только для тестовых стендов
    'enable_stub_handler' => 'N',
];
