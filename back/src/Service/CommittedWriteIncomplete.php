<?php

declare(strict_types=1);

namespace SymSvel\Module\Settings\Service;

/**
 * A synchronous write participant has committed the metadata mutation,
 * but a required subsequent operation failed. Never throw this for an
 * uncertain SQL commit or for a rolled-back transaction. Never replay
 * the original write as compensation.
 */
final class CommittedWriteIncomplete extends \RuntimeException
{
    public const CODE = 'committed_write_incomplete';

    public function __construct(\Throwable $previous)
    {
        parent::__construct(self::CODE,0,$previous);
    }
}
