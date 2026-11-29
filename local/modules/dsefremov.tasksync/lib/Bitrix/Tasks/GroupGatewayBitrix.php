<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Tasks;

use Bitrix\Socialnetwork\WorkgroupTable;
use Dsefremov\Tasksync\Entity\Group\GroupGateway;

/** Рабочие группы (#20) через socialnetwork: поиск по названию, создание CSocNetGroup::CreateGroup */
final class GroupGatewayBitrix implements GroupGateway
{
    public function get(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $g = WorkgroupTable::getList(['select' => ['NAME', 'DESCRIPTION', 'OWNER_ID', 'VISIBLE', 'OPENED'], 'filter' => ['=ID' => $id]])->fetch();
        if ($g === false) {
            return null;
        }

        return [
            'NAME' => (string) $g['NAME'],
            'DESCRIPTION' => (string) $g['DESCRIPTION'],
            'OWNER_ID' => (int) $g['OWNER_ID'],
            'VISIBLE' => $g['VISIBLE'] === 'Y',
            'OPENED' => $g['OPENED'] === 'Y',
        ];
    }

    public function findByName(string $name): array
    {
        $ids = [];
        $rows = WorkgroupTable::getList(['select' => ['ID'], 'filter' => ['=NAME' => $name], 'order' => ['ID' => 'ASC'], 'limit' => 10]);
        while ($g = $rows->fetch()) {
            $ids[] = (int) $g['ID'];
        }

        return $ids;
    }

    public function create(array $group): int
    {
        $subject = \CSocNetGroupSubject::GetList(['SORT' => 'ASC'], ['SITE_ID' => \CSite::GetDefSite()], false, false, ['ID'])->Fetch();
        $owner = $group['OWNER_ID'] > 0 ? $group['OWNER_ID'] : (int) \Bitrix\Tasks\Util\User::getAdminId();
        $id = (int) \CSocNetGroup::CreateGroup($owner, [
            'SITE_ID' => \CSite::GetDefSite(),
            'NAME' => $group['NAME'],
            'DESCRIPTION' => $group['DESCRIPTION'],
            'VISIBLE' => $group['VISIBLE'] ? 'Y' : 'N',
            'OPENED' => $group['OPENED'] ? 'Y' : 'N',
            'SUBJECT_ID' => \is_array($subject) ? (int) $subject['ID'] : 1,
            'INITIATE_PERMS' => 'E',
            'SPAM_PERMS' => 'K',
        ]);
        if ($id <= 0) {
            global $APPLICATION;
            $ex = $APPLICATION->GetException();
            throw new \RuntimeException('CSocNetGroup::CreateGroup: ' . ($ex ? $ex->GetString() : 'ошибка'));
        }

        return $id;
    }
}
