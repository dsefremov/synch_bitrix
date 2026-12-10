<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Dsefremov\Tasksync\Module;

/**
 * От чьего имени применяются входящие изменения (ADR-018). Автор изменения известен по GUID — от его
 * имени; иначе — технический пользователь синхронизации (опция tech_user_id, по умолчанию 1). Нужен
 * глобальный $USER: корзина и история задач берут текущего пользователя — без него в корзине
 * «<Без имени>» (CLI-воркер, приём от пира без сессии).
 */
final class ActingUser
{
    public const OPTION = 'tech_user_id';
    public const DEFAULT_TECH_USER = 1;

    public static function techUserId(): int
    {
        $id = (int) Option::get(Module::ID, self::OPTION, (string) self::DEFAULT_TECH_USER);

        return $id > 0 ? $id : self::DEFAULT_TECH_USER;
    }

    /** Текущий пользователь процесса (0 — нет: CLI, агент) */
    public static function current(): int
    {
        global $USER;

        return \is_object($USER) && method_exists($USER, 'GetID') ? (int) $USER->GetID() : 0;
    }

    /** Пользователь для вызовов API (права, «кто изменил»): текущий, иначе технический */
    public static function id(): int
    {
        $id = self::current();

        return $id > 0 ? $id : self::techUserId();
    }

    /**
     * @param \Closure(): array<string, mixed> $apply
     *
     * @return array<string, mixed>
     */
    public static function run(?int $userId, \Closure $apply): array
    {
        global $USER;
        if (!\is_object($USER) || !($USER instanceof \CUser)) {
            $USER = new \CUser();
        }
        $previous = self::current();
        $target = $userId !== null && $userId > 0 ? $userId : self::techUserId();
        if ($previous === $target) {
            return $apply();
        }
        // без записи входа и cookie; неактивный (ещё не активированный) автор — технический пользователь
        if ($USER->Authorize($target, false, false) !== true && $target !== self::techUserId()) {
            $USER->Authorize(self::techUserId(), false, false);
        }
        // коды доступа (b_user_access) у только что созданного пользователя (автосоздание, ADR-008) ещё не посчитаны —
        // без них задачи отказывают в правах («Недостаточно прав для создания задачи») и шлюз уходит на технического
        // пользователя: колокольчики и история — от admin (приёмка #33–34). Пересчёт — только если нужен (CAccess)
        if (class_exists(\CAccess::class)) {
            (new \CAccess())->UpdateCodes(['USER_ID' => self::current()]);
        }
        try {
            return $apply();
        } finally {
            if ($previous > 0) {
                $USER->Authorize($previous, false, false);
            } else {
                self::forget();
            }
        }
    }

    /**
     * Снять авторизацию процесса без CUser::Logout(): Logout меняет идентификатор сессии, а каждый
     * обработчик onRegenerateSessionId (SessionLocalStorageManager) регистрирует ещё один — число
     * обработчиков удваивается на каждый вызов, и пачка из пары десятков конвертов зависала на минуты
     * (этап 4, наблюдение e2e). Сессии здесь нет (CLI, приём от пира), события выхода не нужны.
     */
    private static function forget(): void
    {
        global $USER;
        $session = Application::getInstance()->getKernelSession();
        unset($session['SESS_AUTH'], $session['SESS_OPERATIONS'], $session['fixed_session_id']);
        $USER = new \CUser();
    }
}
