<?php
// Автозагрузка классов модуля efremoz.newyear (регистрируется Bitrix при Loader::includeModule).
\Bitrix\Main\Loader::registerAutoLoadClasses('efremoz.newyear', [
    'Efremoz\\Newyear\\EventHandler' => 'lib/EventHandler.php',
]);
