<?php
// Автозагрузка классов модуля efremoz.newyear (регистрируется Bitrix при Loader::includeModule).
\Bitrix\Main\Loader::registerAutoLoadClasses('efremoz.newyear', [
    'Efremoz\\Newyear\\Assets' => 'lib/Assets.php',
    'Efremoz\\Newyear\\EventHandler' => 'lib/EventHandler.php',
    'Efremoz\\Newyear\\Period' => 'lib/Period.php',
    'Efremoz\\Newyear\\Requirements' => 'lib/Requirements.php',
    'Efremoz\\Newyear\\Settings' => 'lib/Settings.php',
]);
