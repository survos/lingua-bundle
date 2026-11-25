<?php

declare(strict_types=1);

namespace Survos\LinguaBundle\Storage;

use Survos\DuckDbBundle\ConnectionCoordinator;
use Survos\DuckDbBundle\CoordinatedSession;

/** Persistent local projection of the strings and translations requested by this app. */
final class DuckDbTranslationStore
{
    private bool $initialized = false;

    public function __construct(private readonly string $path)
    {
        if (!in_array('duckdb', \PDO::getAvailableDrivers(), true)) {
            throw new \LogicException('Lingua DuckDB storage requires the PDO DuckDB extension. Use storage: app on runtimes without it.');
        }
        if (!class_exists(ConnectionCoordinator::class)) {
            throw new \LogicException('Lingua DuckDB storage requires survos/duckdb-bundle with ConnectionCoordinator support.');
        }
        if ('' === $path || !str_starts_with($path, '/') || !is_dir(dirname($path))) {
            throw new \InvalidArgumentException('Lingua DuckDB path must be absolute, with an existing persistent parent directory.');
        }
    }

    public function initialize(): void
    {
        if ($this->initialized) {
            return;
        }
        (new ConnectionCoordinator())->write($this->path, static function (CoordinatedSession $db): void {
            $db->execute('CREATE TABLE IF NOT EXISTS str (code VARCHAR PRIMARY KEY, source_locale VARCHAR NOT NULL, source VARCHAR NOT NULL, context VARCHAR, meta JSON NOT NULL)');
            $db->execute("CREATE TABLE IF NOT EXISTS str_tr (str_code VARCHAR NOT NULL REFERENCES str(code), target_locale VARCHAR NOT NULL, engine VARCHAR, text VARCHAR, status VARCHAR NOT NULL DEFAULT 'new', updated_at TIMESTAMP, meta JSON NOT NULL, PRIMARY KEY (str_code, target_locale))");
        });
        $this->initialized = true;
    }

    /** @param array<string,array{source:string,sourceLocale:string,context:?string,meta:array,targetLocales:list<string>}> $sources */
    public function register(array $sources, array $translations = []): void
    {
        $this->write(static function (CoordinatedSession $db) use ($sources, $translations): void {
            foreach ($sources as $code => $row) {
                $existing = $db->fetchAll('SELECT source, source_locale FROM str WHERE code = ?', [$code]);
                if ([] === $existing) {
                    $db->execute('INSERT INTO str VALUES (?, ?, ?, ?, ?)', [$code, $row['sourceLocale'], $row['source'], $row['context'], json_encode($row['meta'], JSON_THROW_ON_ERROR)]);
                } else {
                    // Catalogue keys are stable even when their source text changes. Never serve the old translation.
                    if ($existing[0]['source'] !== $row['source'] || $existing[0]['source_locale'] !== $row['sourceLocale']) {
                        $db->execute("UPDATE str_tr SET text = NULL, engine = NULL, status = 'stale', updated_at = CURRENT_TIMESTAMP WHERE str_code = ?", [$code]);
                    }
                    $db->execute('UPDATE str SET source_locale = ?, source = ?, context = ?, meta = ? WHERE code = ?', [$row['sourceLocale'], $row['source'], $row['context'], json_encode($row['meta'], JSON_THROW_ON_ERROR), $code]);
                }
                foreach ($row['targetLocales'] as $locale) {
                    if ('' !== $locale && $locale !== $row['sourceLocale']) {
                        $db->execute("INSERT INTO str_tr (str_code, target_locale, meta) VALUES (?, ?, '{}') ON CONFLICT DO NOTHING", [$code, $locale]);
                    }
                }
            }
            foreach ($translations as $row) {
                if ('' !== ($row['text'] ?? '')) {
                    self::applyRow($db, $row['str_code'], $row['target_locale'], $row['text'], $row['engine'] ?? null);
                }
            }
        });
    }

    public function ensure(array $locales): void
    {
        $this->write(static function (CoordinatedSession $db) use ($locales): void {
            foreach ($locales as $locale) {
                $db->execute("INSERT INTO str_tr (str_code, target_locale, meta) SELECT code, ?, '{}' FROM str WHERE source_locale <> ? ON CONFLICT DO NOTHING", [$locale, $locale]);
            }
        });
    }

    public function sources(): array
    {
        return $this->query('SELECT * FROM str ORDER BY code');
    }

    public function pending(array $locales = [], int $limit = 0): array
    {
        $sql = "SELECT t.str_code, t.target_locale, s.source_locale, s.source AS original FROM str_tr t JOIN str s ON s.code = t.str_code WHERE (t.text IS NULL OR t.text = '')";
        if ($locales) {
            $sql .= ' AND t.target_locale IN ('.implode(',', array_fill(0, count($locales), '?')).')';
        }
        $sql .= ' ORDER BY t.target_locale, s.source_locale, t.str_code';
        if ($limit > 0) {
            $sql .= ' LIMIT '.$limit;
        }

        return $this->query($sql, array_values($locales));
    }

    public function translations(array $codes, string $locale): array
    {
        if (!$codes) {
            return [];
        }
        $rows = $this->query("SELECT str_code, text FROM str_tr WHERE target_locale = ? AND text IS NOT NULL AND text <> '' AND str_code IN (".implode(',', array_fill(0, count($codes), '?')).')', [$locale, ...array_values($codes)]);

        return array_column($rows, 'text', 'str_code');
    }

    public function catalogue(string $locale, string $domain): array
    {
        $rows = $this->query("SELECT s.code, s.meta, t.text FROM str s JOIN str_tr t ON t.str_code = s.code WHERE s.context = ? AND t.target_locale = ? AND t.text IS NOT NULL AND t.text <> ''", [$domain, $locale]);
        $messages = [];
        foreach ($rows as $row) {
            $meta = is_array($row['meta']) ? $row['meta'] : json_decode($row['meta'], true, flags: JSON_THROW_ON_ERROR);
            $messages[$meta['key'] ?? $row['code']] = $row['text'];
        }

        return $messages;
    }

    /** Returns null for an unknown local request, false for a replay, true for a change. */
    public function apply(string $code, string $locale, string $text, ?string $engine): ?bool
    {
        return $this->write(static fn (CoordinatedSession $db) => self::applyRow($db, $code, $locale, $text, $engine));
    }

    private static function applyRow(CoordinatedSession $db, string $code, string $locale, string $text, ?string $engine): ?bool
    {
        $rows = $db->fetchAll('SELECT text, engine, status FROM str_tr WHERE str_code = ? AND target_locale = ?', [$code, $locale]);
        if (!$rows || '' === $text) {
            return null;
        }
        $row = $rows[0];
        $engine ??= $row['engine'];
        if ($row['text'] === $text && $row['engine'] === $engine && 'translated' === $row['status']) {
            return false;
        }
        $db->execute("UPDATE str_tr SET text = ?, engine = ?, status = 'translated', updated_at = CURRENT_TIMESTAMP WHERE str_code = ? AND target_locale = ?", [$text, $engine, $code, $locale]);

        return true;
    }

    public function completion(array $locales = []): array
    {
        $rows = $this->query("SELECT target_locale AS locale, count(*) AS total, sum(CASE WHEN text IS NOT NULL AND text <> '' THEN 1 ELSE 0 END) AS translated FROM str_tr GROUP BY target_locale");
        $stats = [];
        foreach ($locales as $locale) {
            $stats[$locale] = ['total' => 0, 'translated' => 0, 'missing' => 0, 'pct' => 0.0];
        }
        foreach ($rows as $row) {
            if ($locales && !in_array($row['locale'], $locales, true)) {
                continue;
            }
            $total = (int) $row['total'];
            $translated = (int) $row['translated'];
            $stats[$row['locale']] = ['total' => $total, 'translated' => $translated, 'missing' => $total - $translated, 'pct' => round(100 * $translated / $total, 1)];
        }
        ksort($stats);

        return $stats;
    }

    private function query(string $sql, array $parameters = []): array
    {
        $this->initialize();

        return (new ConnectionCoordinator())->read($this->path, static fn (CoordinatedSession $db) => $db->fetchAll($sql, $parameters));
    }

    private function write(callable $operation): mixed
    {
        $this->initialize();

        return (new ConnectionCoordinator())->write($this->path, $operation);
    }
}
