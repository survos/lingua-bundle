<?php

declare(strict_types=1);

namespace Survos\LinguaBundle\Command;

use Doctrine\DBAL\Connection;
use Survos\LinguaBundle\Storage\StorageSelection;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Explicit maintenance operations; changing configuration never moves data implicitly. */
final class LinguaStorageService
{
    public function __construct(private readonly StorageSelection $storage, private readonly Connection $connection)
    {
    }

    #[AsCommand('lingua:storage:ensure', 'Ensure requested locales in the DuckDB translation cache')]
    public function ensure(SymfonyStyle $io, #[Argument('Comma-separated target locales')] string $locales): int
    {
        $store = $this->storage->duckdb ?? throw new \LogicException('Use babel:ensure with storage: app.');
        $targets = array_values(array_filter(array_map('trim', explode(',', $locales))));
        if (!$targets) {
            throw new \InvalidArgumentException('At least one target locale is required.');
        }
        $store->ensure($targets);
        $io->success('Local translation requests ensured.');

        return Command::SUCCESS;
    }

    #[AsCommand('lingua:storage:status', 'Show the selected local translation store and DuckDB coverage')]
    public function status(SymfonyStyle $io): int
    {
        if (!$store = $this->storage->duckdb) {
            $io->success('Storage: app. Use babel:stats for coverage.');

            return Command::SUCCESS;
        }
        $io->title('Storage: duckdb');
        $rows = [];
        foreach ($store->completion() as $locale => $stats) {
            $rows[] = [$locale, $stats['total'], $stats['translated'], $stats['missing']];
        }
        $io->table(['Locale', 'Requested', 'Translated', 'Missing'], $rows);

        return Command::SUCCESS;
    }

    #[AsCommand('lingua:storage:import-app', 'Seed an empty DuckDB cache from standard Babel application tables (app tables unchanged)')]
    public function importApp(SymfonyStyle $io): int
    {
        $store = $this->storage->duckdb ?? throw new \LogicException('Select storage: duckdb before importing.');
        if ($store->sources()) {
            throw new \LogicException('Import requires an empty DuckDB cache; existing translations will not be overwritten.');
        }
        $sources = [];
        foreach ($this->connection->fetchAllAssociative('SELECT code, source, source_locale, context, meta FROM str ORDER BY code') as $row) {
            $sources[$row['code']] = ['source' => $row['source'], 'sourceLocale' => $row['source_locale'], 'context' => $row['context'], 'meta' => is_array($row['meta']) ? $row['meta'] : json_decode($row['meta'] ?? '{}', true, flags: JSON_THROW_ON_ERROR), 'targetLocales' => []];
        }
        $translations = [];
        foreach ($this->connection->fetchAllAssociative('SELECT str_code, target_locale, text, engine FROM str_tr ORDER BY id') as $row) {
            if (!isset($sources[$row['str_code']])) {
                throw new \LogicException('Orphan translation found; repair the app source data before importing.');
            }
            $sources[$row['str_code']]['targetLocales'][] = $row['target_locale'];
            // Match Babel hydration: newest nonblank row wins; blank stubs cannot hide it.
            if (null !== $row['text'] && '' !== $row['text']) {
                $translations[$row['str_code'].':'.$row['target_locale']] = $row;
            }
        }
        $store->register($sources, array_values($translations));
        $io->success(sprintf('Imported %d sources and %d canonical translations. App tables unchanged.', count($sources), count($translations)));

        return Command::SUCCESS;
    }
}
