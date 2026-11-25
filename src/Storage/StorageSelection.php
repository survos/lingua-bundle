<?php

declare(strict_types=1);

namespace Survos\LinguaBundle\Storage;

/** Runtime selection allows env placeholders without a production dependency on DuckDB. */
final class StorageSelection
{
    public readonly ?DuckDbTranslationStore $duckdb;

    public function __construct(string $storage = 'app', string $duckdbPath = '')
    {
        $this->duckdb = match ($storage) {
            'app' => null,
            'duckdb' => new DuckDbTranslationStore($duckdbPath),
            default => throw new \InvalidArgumentException('survos_lingua.storage must be app or duckdb.'),
        };
    }
}
