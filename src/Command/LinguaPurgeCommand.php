<?php

declare(strict_types=1);

namespace Survos\LinguaBundle\Command;

use Doctrine\DBAL\Connection;
use Survos\BabelBundle\Runtime\BabelSchema;
use Survos\BabelBundle\Service\BabelStats;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Start the app's translation exchange over: delete babel's STR_TR rows (and, by default, STR).
 *
 * Nothing is lost that cannot be had again. Source strings come back when the carriers are next
 * persisted, and translations come back from lingua's cache on the next push/pull at no engine cost.
 * The app's own entities are not touched; reload them (e.g. the app's import with --purge) so
 * babel's flush listener re-registers their strings.
 */
#[AsCommand('lingua:purge', 'Delete babel STR_TR (and STR) rows so translations can be requested again from scratch')]
final readonly class LinguaPurgeCommand
{
    public function __construct(
        private Connection $connection,
        private BabelStats $stats,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Actually delete. Without it, only show what would be deleted.')]
        bool $force = false,
        #[Option('Delete only STR_TR (translations and blank requests), keeping STR source strings.')]
        bool $translationsOnly = false,
    ): int {
        $strCount = $this->stats->strCount();
        $trCount = array_sum(array_column($this->stats->locales(), 'rows'));
        $withText = array_sum(array_column($this->stats->locales(), 'withText'));

        $io->title('Lingua purge');
        $io->listing(array_filter([
            sprintf('%s: %d rows (%d with text)', BabelSchema::STR_TR_TABLE, $trCount, $withText),
            $translationsOnly ? null : sprintf('%s: %d rows', BabelSchema::STR_TABLE, $strCount),
        ]));

        if (!$force) {
            $io->note('Dry run. Re-run with --force to delete.');

            return Command::SUCCESS;
        }

        $this->connection->transactional(function (Connection $db) use ($translationsOnly): void {
            $db->executeStatement('DELETE FROM '.BabelSchema::STR_TR_TABLE);
            if (!$translationsOnly) {
                $db->executeStatement('DELETE FROM '.BabelSchema::STR_TABLE);
            }
        });

        $io->success(sprintf('Deleted %d %s rows%s.', $trCount, BabelSchema::STR_TR_TABLE, $translationsOnly ? '' : sprintf(' and %d %s rows', $strCount, BabelSchema::STR_TABLE)));

        return Command::SUCCESS;
    }
}
