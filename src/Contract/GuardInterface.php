<?php

declare(strict_types=1);

namespace acme\webguard\Contract;

use acme\webguard\Dto\RequestContext;

/**
 * Контракт отдельной проверки конвейера WebGuard.
 *
 * В Joomla-плагине каждая проверка была хелпером с методом check(),
 * а блокировка выполнялась колбэками. Здесь контракт единый и
 * возвращает bool, чтобы конвейер мог отличить два исхода:
 *
 *   - guard прервал запрос (через Blocker — вызов `never` не возвращается);
 *   - guard вернул `true`  — запрос разрешён, остальные проверки не нужны
 *     (так работает белый список);
 *   - guard вернул `false` — проверка пройдена, конвейер идёт дальше.
 *
 * Возврат bool вместо void принципиален для WhitelistGuard: правило белого
 * списка — это не «ничего не произошло», а решение пропустить запрос.
 *
 * @package acme\webguard\Contract
 */
interface GuardInterface
{
    /**
     * Выполняет проверку.
     *
     * @return bool true — запрос разрешён, конвейер останавливается;
     *              false — проверка пройдена, продолжаем следующие
     */
    public function check(RequestContext $ctx): bool;
}
