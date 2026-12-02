<?php

declare(strict_types=1);

namespace Survos\LinguaBundle\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand('lingua:harvest:routes', 'Harvest route names into babel Str storage (context "routing"), humanized for translation.')]
final class LinguaHarvestRoutesCommand
{
    public function __construct(private readonly LinguaHarvestCommand $harvester)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Engine for the new translation rows (e.g. "lecto-v2"). Default: survos_lingua.engine.')]
        ?string $engine = null,
    ): int {
        return $this->harvester->harvestRoutes($io, $engine);
    }
}
