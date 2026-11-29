<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Tasks;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\UserTable;
use Dsefremov\Tasksync\Entity\User\UserGateway;

/**
 * Пользователи портала (#20). Системные (EXTERNAL_AUTH_ID задан: боты, анонимный покупатель…) не
 * синхронизируются. Создание — ADR-008: сначала ACTIVE=N (нет записи в ленте, писем CUser::Add не шлёт),
 * затем включение, если на источнике активен; случайный пароль; корневой отдел структуры (сотрудник,
 * а не экстранет); email обязателен — при пустом служебный адрес по шаблону.
 */
final class UserGatewayBitrix implements UserGateway
{
    public function __construct(private readonly string $nodeId) {}

    public function get(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $u = UserTable::getList([
            'select' => ['LOGIN', 'EMAIL', 'XML_ID', 'NAME', 'LAST_NAME', 'ACTIVE', 'EXTERNAL_AUTH_ID'],
            'filter' => ['=ID' => $id],
        ])->fetch();
        if ($u === false || (string) $u['EXTERNAL_AUTH_ID'] !== '') {
            return null;
        }

        return [
            'LOGIN' => (string) $u['LOGIN'],
            'EMAIL' => (string) $u['EMAIL'],
            'XML_ID' => (string) $u['XML_ID'],
            'NAME' => (string) $u['NAME'],
            'LAST_NAME' => (string) $u['LAST_NAME'],
            'ACTIVE' => $u['ACTIVE'] === 'Y',
        ];
    }

    public function findByXmlId(string $xmlId): array
    {
        return $this->find('=XML_ID', $xmlId);
    }

    public function findByEmail(string $email): array
    {
        return $this->find('=EMAIL', $email);
    }

    public function findByLogin(string $login): array
    {
        return $this->find('=LOGIN', $login);
    }

    public function create(array $user): int
    {
        $password = bin2hex(random_bytes(12)) . 'Aa1!';
        $fields = [
            'LOGIN' => $user['LOGIN'],
            'EMAIL' => $user['EMAIL'] !== '' ? $user['EMAIL'] : sprintf('tasksync+%s@%s.invalid', preg_replace('/[^a-z0-9._-]/i', '_', $user['LOGIN']), $this->nodeId),
            'NAME' => $user['NAME'],
            'LAST_NAME' => $user['LAST_NAME'],
            'XML_ID' => $user['XML_ID'],
            'ACTIVE' => 'N',
            'PASSWORD' => $password,
            'CONFIRM_PASSWORD' => $password,
        ];
        $department = $this->rootDepartment();
        if ($department > 0) {
            $fields['UF_DEPARTMENT'] = [$department];
        }
        $cuser = new \CUser();
        $id = (int) $cuser->Add($fields);
        if ($id <= 0) {
            throw new \RuntimeException('CUser::Add: ' . strip_tags((string) $cuser->LAST_ERROR));
        }
        if ($user['ACTIVE']) {
            $cuser->Update($id, ['ACTIVE' => 'Y']);
        }

        return $id;
    }

    /** @return list<int> */
    private function find(string $filter, string $value): array
    {
        if ($value === '') {
            return [];
        }
        $ids = [];
        $rows = UserTable::getList(['select' => ['ID'], 'filter' => [$filter => $value, '=EXTERNAL_AUTH_ID' => null], 'order' => ['ID' => 'ASC'], 'limit' => 10]);
        while ($u = $rows->fetch()) {
            $ids[] = (int) $u['ID'];
        }

        return $ids;
    }

    private function rootDepartment(): int
    {
        if (!Loader::includeModule('iblock')) {
            return 0;
        }
        $iblock = (int) Option::get('intranet', 'iblock_structure', 0);
        if ($iblock <= 0) {
            return 0;
        }
        $s = \CIBlockSection::GetList(['LEFT_MARGIN' => 'ASC'], ['IBLOCK_ID' => $iblock, 'SECTION_ID' => false], false, ['ID'])->Fetch();

        return \is_array($s) ? (int) $s['ID'] : 0;
    }
}
