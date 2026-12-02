<?php

declare(strict_types=1);

namespace Survos\LinguaBundle\Workflow;

use Doctrine\ORM\EntityManagerInterface;
use Survos\BabelBundle\Entity\Base\StrTranslationBase;
use Survos\BabelBundle\Entity\Str as BabelStr;
use Survos\BabelBundle\Entity\StrTranslation as BabelStrTranslation;
use Survos\BabelBundle\Event\StringsRegisteredEvent;
use Survos\Lingua\Contracts\Dto\BatchRequest;
use Survos\LinguaBundle\Service\LinguaClient;
use Survos\WorkflowMessengerBundle\Attribute\AsBatchTransitionListener;
use Survos\WorkflowMessengerBundle\Event\BatchTransitionEvent;
use Survos\WorkflowMessengerBundle\Message\SubjectReference;
use Survos\WorkflowMessengerBundle\Service\TransitionDispatcher;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * The two ends of the "dispatch" transition of the str_tr workflow.
 *
 * - Kickoff: babel writes STR_TR rows with raw SQL, so Doctrine's lifecycle events (and with them
 *   workflow-extras' `next` kickoff) never see them. Babel announces them instead; this queues their
 *   "dispatch" on lingua.dispatch.
 * - Send: the worker hands this listener up to StrTrWorkflow::BATCH rows at a time; it sends one
 *   request to lingua per (source locale, target locale, engine), with each row's str code as ref.
 */
final readonly class StrTrDispatchListener
{
    public function __construct(
        private EntityManagerInterface $em,
        private TransitionDispatcher $transitions,
        private LinguaClient $client,
    ) {
    }

    #[AsEventListener]
    public function onStringsRegistered(StringsRegisteredEvent $event): void
    {
        $wanted = [];
        foreach ($event->rows as $row) {
            $wanted[$row['strCode']][$row['targetLocale']] = true;
        }
        $class = self::translationClass();
        $rows = $this->em->getRepository($class)->findBy(['strCode' => array_keys($wanted), 'marking' => StrTrWorkflow::PLACE_NEW]);

        $this->transitions->batch(function () use ($rows, $wanted, $class): void {
            foreach ($rows as $row) {
                if (isset($wanted[$row->strCode][$row->targetLocale])) {
                    $this->transitions->dispatch(StrTrWorkflow::WORKFLOW_NAME, new SubjectReference($class, (string) $row->id), StrTrWorkflow::TRANSITION_DISPATCH);
                }
            }
        });
    }

    #[AsBatchTransitionListener(StrTrWorkflow::WORKFLOW_NAME, StrTrWorkflow::TRANSITION_DISPATCH)]
    public function send(BatchTransitionEvent $event): void
    {
        /** @var list<StrTranslationBase> $rows */
        $rows = array_values(array_filter($event->subjects, static fn ($s) => $s instanceof StrTranslationBase));
        if ([] === $rows) {
            return;
        }
        $sources = [];
        foreach ($this->em->getRepository(self::strClass())->findBy(['code' => array_values(array_unique(array_map(static fn ($r) => $r->strCode, $rows)))]) as $str) {
            $sources[$str->code] = $str;
        }

        $groups = [];
        foreach ($rows as $row) {
            $str = $sources[$row->strCode] ?? null;
            if (null === $str || '' === (string) $str->source) {
                continue;
            }
            $engine = $row->engine ?? $this->client->defaultEngine;
            $key = $str->sourceLocale.'|'.$row->targetLocale.'|'.($engine ?? '');
            $groups[$key] ??= ['source' => $str->sourceLocale, 'target' => $row->targetLocale, 'engine' => $engine, 'texts' => [], 'refs' => []];
            $groups[$key]['texts'][] = $str->source;
            $groups[$key]['refs'][] = $row->strCode;
        }

        foreach ($groups as $g) {
            $result = $this->client->requestBatch(new BatchRequest(source: $g['source'], target: [$g['target']], texts: $g['texts'], engine: $g['engine'], refs: $g['refs']));
            if (($result['status'] ?? null) !== 'ok') {
                // Throwing nacks the whole group; the worker retries it.
                throw new \RuntimeException(sprintf('Lingua did not accept %d %s texts (%s→%s): %s', \count($g['texts']), $g['engine'] ?? 'default', $g['source'], $g['target'], json_encode($result)));
            }
        }
    }

    private static function translationClass(): string
    {
        return class_exists('App\\Entity\\StrTranslation') ? 'App\\Entity\\StrTranslation' : BabelStrTranslation::class;
    }

    private static function strClass(): string
    {
        return class_exists('App\\Entity\\Str') ? 'App\\Entity\\Str' : BabelStr::class;
    }
}
