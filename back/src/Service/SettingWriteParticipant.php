<?php

declare(strict_types=1);

namespace SymSvel\Module\Settings\Service;

use Doctrine\DBAL\Connection;

/**
 * Synchronous runtime setting-write boundary, not a notification.
 * A participant owns the surrounding transaction and external lock, if any.
 * It must invoke the supplied write exactly once, synchronously, or refuse.
 * It must not flush Settings again or retain the callable for later use.
 * Only one participant may match a given flush.
 */
interface SettingWriteParticipant
{
    /** @param list<string> $keys */
    public function supports(array $keys): bool;

    /** @param list<string> $keys @param callable():void $write */
    public function write(Connection $connection,array $keys,callable $write): void;
}
