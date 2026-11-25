<?php

declare(strict_types=1);

namespace Survos\LinguaBundle\Tests\Storage;

use PHPUnit\Framework\TestCase;
use Survos\LinguaBundle\Storage\DuckDbTranslationStore;
use Survos\LinguaBundle\Storage\StorageSelection;

final class DuckDbTranslationStoreTest extends TestCase
{
    private string $directory;
    private DuckDbTranslationStore $store;

    protected function setUp(): void
    {
        if (!in_array('duckdb', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO DuckDB is not installed.');
        }
        $this->directory = sys_get_temp_dir().'/lingua-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory);
        $this->store = new DuckDbTranslationStore($this->directory.'/translations.duckdb');
    }

    protected function tearDown(): void
    {
        if (isset($this->directory)) {
            foreach (glob($this->directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($this->directory);
        }
    }

    public function testPersistenceReplayAndSourceInvalidation(): void
    {
        $source = ['source' => 'A chair', 'sourceLocale' => 'en', 'context' => 'products', 'meta' => ['key' => 'chair'], 'targetLocales' => ['en', 'es']];
        $this->store->register(['chair' => $source]);
        $this->store->register(['chair' => $source]);
        self::assertCount(1, $this->store->pending());
        self::assertNull($this->store->apply('unknown', 'es', 'Desconocido', 'test'));
        self::assertTrue($this->store->apply('chair', 'es', 'Una silla', 'test'));
        self::assertFalse($this->store->apply('chair', 'es', 'Una silla', null));
        $reopened = new DuckDbTranslationStore($this->directory.'/translations.duckdb');
        self::assertSame(['chair' => 'Una silla'], $reopened->translations(['chair'], 'es'));
        self::assertSame(['chair' => 'Una silla'], $reopened->catalogue('es', 'products'));
        self::assertSame([], $reopened->pending());
        self::assertSame(100.0, $reopened->completion()['es']['pct']);
        $source['source'] = 'A red chair';
        $reopened->register(['chair' => $source]);
        self::assertSame([], $reopened->translations(['chair'], 'es'));
        self::assertCount(1, $reopened->pending());
        $reopened->ensure(['es', 'fr']);
        self::assertCount(2, $reopened->pending());
    }

    public function testPullAndCallbackNeverReadApplicationTables(): void
    {
        $selection = new StorageSelection('duckdb', $this->directory.'/translations.duckdb');
        $selection->duckdb->register(['chair' => ['source' => 'A chair', 'sourceLocale' => 'en', 'context' => null, 'meta' => [], 'targetLocales' => ['es']]]);
        $hash = \Survos\Lingua\Core\Identity\HashUtil::calcSourceKey('A chair', 'en');
        $http = new \Symfony\Component\HttpClient\MockHttpClient(function () use ($hash, $selection) {
            // A second connection during HTTP proves that no DuckDB connection/file lock spans the call.
            self::assertCount(1, $selection->duckdb->pending());

            return new \Symfony\Component\HttpClient\Response\MockResponse(json_encode([$hash => 'Una silla'], JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        });
        $em = $this->createMock(\Doctrine\ORM\EntityManagerInterface::class);
        $em->expects(self::never())->method('createQueryBuilder');
        $em->expects(self::never())->method('getRepository');
        $em->expects(self::never())->method('flush');
        $logger = new \Psr\Log\NullLogger();
        $client = new \Survos\LinguaBundle\Service\LinguaClient($http, $this->createStub(\Symfony\Component\HttpKernel\HttpKernelInterface::class), $logger, server: 'https://lingua.example');
        $pull = new \Survos\LinguaBundle\Command\LinguaPullBabelCommand($em, $client, ['es'], $selection);
        $io = new \Symfony\Component\Console\Style\SymfonyStyle(new \Symfony\Component\Console\Input\ArrayInput([]), new \Symfony\Component\Console\Output\BufferedOutput());
        self::assertSame(0, $pull($io, targets: 'es'));
        self::assertSame(['chair' => 'Una silla'], $selection->duckdb->translations(['chair'], 'es'));
        $dispatcher = $this->createMock(\Symfony\Contracts\EventDispatcher\EventDispatcherInterface::class);
        $dispatcher->expects(self::once())->method('dispatch')->willReturnArgument(0);
        $applier = new \Survos\LinguaBundle\Service\TranslationUpdateApplier($em, $dispatcher, $logger, $selection);
        $updates = [new \Survos\LinguaBundle\Dto\TranslationUpdate('chair', 'es', 'test', 'Una silla')];
        self::assertSame(['applied' => 1, 'changed' => 1, 'skipped' => 0], $applier->applyBatch($updates));
        self::assertSame(['applied' => 1, 'changed' => 0, 'skipped' => 0], $applier->applyBatch($updates));
    }

    public function testBatchFailureRollsBackSourcesAndRequests(): void
    {
        $source = ['source' => 'Test', 'sourceLocale' => 'en', 'context' => null, 'meta' => [], 'targetLocales' => ['es']];
        try {
            $this->store->register(['test' => $source, 'bad' => [...$source, 'source' => null]]);
            self::fail('Expected NOT NULL violation');
        } catch (\PDOException) {
            self::assertSame([], $this->store->sources());
            self::assertSame([], $this->store->pending());
        }
    }

    public function testDefaultDoesNotOpenAFileAndUnknownStorageFails(): void
    {
        self::assertNull((new StorageSelection())->duckdb);
        $this->expectException(\InvalidArgumentException::class);
        new StorageSelection('typo');
    }
}
