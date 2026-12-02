<?php

declare(strict_types=1);

namespace Survos\LinguaBundle\Controller;

use Survos\BabelBundle\Service\BabelStats;
use Survos\LinguaBundle\Service\LinguaClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/lingua', name: 'lingua_')]
class LinguaController extends AbstractController
{
    public function __construct(
        private readonly LinguaClient $linguaClient,
        private readonly BabelStats $stats,
    ) {
    }

    /** Where this app's strings stand: babel's STR/STR_TR counts, read as lingua's exchange state. */
    #[Route('/', name: 'index')]
    public function index(): Response
    {
        return $this->render('@SurvosLingua/lingua/index.html.twig', [
            'server' => $this->linguaClient->baseUri,
            'strCount' => $this->stats->strCount(),
            'locales' => $this->stats->locales(),
            'markings' => $this->stats->markings(),
            'engines' => $this->stats->engines(),
        ]);
    }
}
