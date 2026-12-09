#!/usr/bin/env bash
# Пароль пользователя admin на стенде = значение из <стенд>/.bx-admin-password (бэкап БД мог содержать другой).
# Пароль передаётся через stdin, в вывод не печатается.  set-admin-password.sh <стенд>
set -euo pipefail
S=${1:?stand}; F=${STANDS_DIR:-/workspace/b24-stands}/$S/.bx-admin-password
sudo -n cat "$F" | sudo -n docker exec -i -u bitrix "${S}_php" php -r '
$_SERVER["DOCUMENT_ROOT"]="/opt/www"; define("NO_KEEP_STATISTIC",true); define("NOT_CHECK_PERMISSIONS",true);
require "/opt/www/bitrix/modules/main/include/prolog_before.php";
$p=trim((string)stream_get_contents(STDIN)); if($p===""){fwrite(STDERR,"пустой пароль\n"); exit(2);}
$u=\Bitrix\Main\UserTable::getList(["filter"=>["=LOGIN"=>"admin"],"select"=>["ID"]])->fetch();
if(!$u){fwrite(STDERR,"нет admin\n"); exit(3);}
$c=\Bitrix\Main\Application::getConnection(); $h=\Bitrix\Main\Security\Password::hash($p);
$c->query("UPDATE b_user SET PASSWORD=\x27".$c->getSqlHelper()->forSql($h)."\x27, ACTIVE=\x27Y\x27, BLOCKED=\x27N\x27, LOGIN_ATTEMPTS=0 WHERE ID=".(int)$u["ID"]);
echo "'"$S"': пароль admin (ID ",$u["ID"],") выставлен из файла\n";'
