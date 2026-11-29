<?php

$MESS['DSEFREMOV_TASKSYNC_TAB_MAIN'] = 'Настройки';
$MESS['DSEFREMOV_TASKSYNC_OPT_NODE_ID'] = 'Идентификатор этого стенда (origin_node)';
$MESS['DSEFREMOV_TASKSYNC_OPT_MAX_FILE_SIZE'] = 'Лимит размера файла, МБ';
$MESS['DSEFREMOV_TASKSYNC_OPT_BATCH'] = 'Размер пакета outbox';
$MESS['DSEFREMOV_TASKSYNC_OPT_RETRY'] = 'Максимум попыток доставки';
$MESS['DSEFREMOV_TASKSYNC_SECRETS_NOTE'] = 'Узел (node_id), адрес второго стенда, ключи HMAC и список IP задаются в /bitrix/.settings_extra.php (ключ dsefremov.tasksync), не здесь.';
$MESS['DSEFREMOV_TASKSYNC_OPT_STUB'] = 'Обработчик-заглушка stub_note (Y/N, только для тестов)';
$MESS['DSEFREMOV_TASKSYNC_OPT_TECH_USER'] = 'Технический пользователь (ID): от его имени применяются изменения неизвестного автора';
$MESS['DSEFREMOV_TASKSYNC_PUSH_MISSING'] = 'Push-сервер не настроен';
$MESS['DSEFREMOV_TASKSYNC_PUSH_MISSING_DETAILS'] = 'Push-сервер — обязательное требование модуля: без него im отключает файлы в чатах, и вложения комментариев задач не синхронизируются. Причина: #REASON#. Настройте push-сервер (Настройки → Push and Pull) и обновите страницу.';
$MESS['DSEFREMOV_TASKSYNC_PUSH_OK'] = 'Push-сервер настроен';
$MESS['DSEFREMOV_TASKSYNC_OPT_EPOCH_MARKER'] = 'Путь к метке эпохи (вне бэкапа БД и файлов сайта; пусто — upload/dsefremov.tasksync/epoch.json)';
$MESS['DSEFREMOV_TASKSYNC_EPOCH_MARKER_WARN'] = 'Метка эпохи лежит под DOCUMENT_ROOT: восстановление стенда из бэкапа сайта сам стенд не обнаружит';
$MESS['DSEFREMOV_TASKSYNC_OPT_RECONCILE_AT'] = 'Ночная сверка по хэшам, ЧЧ:ММ (пусто — выключена)';
$MESS['DSEFREMOV_TASKSYNC_OPT_DEP_MINUTES'] = 'Запрос недостающей зависимости у пира через, мин (по умолчанию 10)';
$MESS['DSEFREMOV_TASKSYNC_OPT_ALERT_USERS'] = 'Алерты уровня error в мессенджер: ID пользователей через запятую';
