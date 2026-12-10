<?php

$MESS['DSEFREMOV_TASKSYNC_TAB_MAIN'] = 'Settings';
$MESS['DSEFREMOV_TASKSYNC_OPT_NODE_ID'] = 'This node id (origin_node)';
$MESS['DSEFREMOV_TASKSYNC_OPT_MAX_FILE_SIZE'] = 'File size limit, MB';
$MESS['DSEFREMOV_TASKSYNC_OPT_BATCH'] = 'Outbox batch size';
$MESS['DSEFREMOV_TASKSYNC_OPT_RETRY'] = 'Max delivery attempts';
$MESS['DSEFREMOV_TASKSYNC_SECRETS_NOTE'] = 'Node id, peer URL, HMAC keys and IP allow list live in /bitrix/.settings_extra.php (key dsefremov.tasksync), not here.';
$MESS['DSEFREMOV_TASKSYNC_OPT_STUB'] = 'Stub handler stub_note (Y/N, test stands only)';
$MESS['DSEFREMOV_TASKSYNC_OPT_TECH_USER'] = 'Technical user (ID) for changes with an unknown author';
$MESS['DSEFREMOV_TASKSYNC_PUSH_MISSING'] = 'Push server is not configured';
$MESS['DSEFREMOV_TASKSYNC_PUSH_MISSING_DETAILS'] = 'The push server is a mandatory requirement: without it im disables files in chats and task comment attachments are not synced. Reason: #REASON#. Configure the push server (Settings → Push and Pull) and reload the page.';
$MESS['DSEFREMOV_TASKSYNC_PUSH_OK'] = 'Push server is configured';
$MESS['DSEFREMOV_TASKSYNC_OPT_EPOCH_MARKER'] = 'Epoch marker path (outside DB and site file backups; empty — upload/dsefremov.tasksync/epoch.json)';
$MESS['DSEFREMOV_TASKSYNC_EPOCH_MARKER_WARN'] = 'The epoch marker is under DOCUMENT_ROOT: the stand will not detect its own restore from a site backup';
$MESS['DSEFREMOV_TASKSYNC_OPT_RECONCILE_AT'] = 'Nightly hash reconcile, HH:MM (empty: off)';
$MESS['DSEFREMOV_TASKSYNC_OPT_DEP_MINUTES'] = 'Request a missing dependency from the peer after, min (default 10)';
$MESS['DSEFREMOV_TASKSYNC_OPT_ALERT_USERS'] = 'Error alerts to messenger: user IDs, comma separated';
