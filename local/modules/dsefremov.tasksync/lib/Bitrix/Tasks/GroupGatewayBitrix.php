<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Tasks;

use Bitrix\Socialnetwork\WorkgroupTable;
use Dsefremov\Tasksync\Entity\Group\GroupGateway;

/**
 * Рабочие группы (#20, ADR-033) через socialnetwork: поиск по названию, создание CSocNetGroup::CreateGroup, правка
 * CSocNetGroup::Update, владелец — CSocNetUserToGroup::SetOwner (без чата и уведомлений), участники — низкоуровневые
 * CSocNetUserToGroup::Add/Update/Delete (без приглашений и уведомлений: изменение уже случилось на стенде-источнике).
 */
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

    public function update(int $id, array $fields): void
    {
        if (isset($fields['OWNER_ID']) && $fields['OWNER_ID'] > 0) {
            if (!\CSocNetUserToGroup::SetOwner($fields['OWNER_ID'], $id, [], true, true, true)) {
                throw new \RuntimeException('CSocNetUserToGroup::SetOwner: ' . self::lastError());
            }
        }
        unset($fields['OWNER_ID']);
        $data = [];
        foreach ($fields as $k => $v) {
            $data[$k] = \is_bool($v) ? ($v ? 'Y' : 'N') : $v;
        }
        if ($data !== [] && !\CSocNetGroup::Update($id, $data, false, true, true)) {
            throw new \RuntimeException('CSocNetGroup::Update: ' . self::lastError());
        }
    }

    public function members(int $id): array
    {
        $out = ['MODERATORS' => [], 'MEMBERS' => []];
        $rows = \Bitrix\Socialnetwork\UserToGroupTable::getList(['select' => ['USER_ID', 'ROLE'], 'filter' => ['=GROUP_ID' => $id, '@ROLE' => [SONET_ROLES_MODERATOR, SONET_ROLES_USER]]]);
        while ($r = $rows->fetch()) {
            $out[$r['ROLE'] === SONET_ROLES_MODERATOR ? 'MODERATORS' : 'MEMBERS'][] = (int) $r['USER_ID'];
        }
        sort($out['MODERATORS']);
        sort($out['MEMBERS']);

        return $out;
    }

    public function setMembers(int $id, array $moderators, array $members): void
    {
        $want = array_replace(array_fill_keys($members, SONET_ROLES_USER), array_fill_keys($moderators, SONET_ROLES_MODERATOR));
        $owner = (int) (\Bitrix\Socialnetwork\WorkgroupTable::getById($id)->fetch()['OWNER_ID'] ?? 0);
        $have = [];
        $rows = \Bitrix\Socialnetwork\UserToGroupTable::getList(['select' => ['ID', 'USER_ID', 'ROLE'], 'filter' => ['=GROUP_ID' => $id]]);
        while ($r = $rows->fetch()) {
            $have[(int) $r['USER_ID']] = ['ID' => (int) $r['ID'], 'ROLE' => (string) $r['ROLE']];
        }
        foreach ($have as $user => $rel) {
            if ($user === $owner || $rel['ROLE'] === SONET_ROLES_OWNER) {
                continue;
            }
            if (!isset($want[$user])) {
                if (\in_array($rel['ROLE'], [SONET_ROLES_MODERATOR, SONET_ROLES_USER], true) && !\CSocNetUserToGroup::Delete($rel['ID'], false, true)) {
                    throw new \RuntimeException('CSocNetUserToGroup::Delete: ' . self::lastError());
                }
            } elseif ($rel['ROLE'] !== $want[$user] && !\CSocNetUserToGroup::Update($rel['ID'], ['ROLE' => $want[$user], '=DATE_UPDATE' => \Bitrix\Main\Application::getConnection()->getSqlHelper()->getCurrentDateTimeFunction()])) {
                throw new \RuntimeException('CSocNetUserToGroup::Update: ' . self::lastError());
            }
        }
        $now = \Bitrix\Main\Application::getConnection()->getSqlHelper()->getCurrentDateTimeFunction();
        foreach ($want as $user => $role) {
            if ($user === $owner || isset($have[$user])) {
                continue;
            }
            $ok = \CSocNetUserToGroup::Add([
                'USER_ID' => $user, 'GROUP_ID' => $id, 'ROLE' => $role, 'INITIATED_BY_TYPE' => SONET_INITIATED_BY_GROUP,
                'INITIATED_BY_USER_ID' => $owner > 0 ? $owner : $user, '=DATE_CREATE' => $now, '=DATE_UPDATE' => $now,
            ]);
            if (!$ok) {
                throw new \RuntimeException('CSocNetUserToGroup::Add: ' . self::lastError());
            }
        }
    }

    private static function lastError(): string
    {
        global $APPLICATION;
        $ex = $APPLICATION->GetException();

        return $ex ? $ex->GetString() : 'ошибка';
    }
}
