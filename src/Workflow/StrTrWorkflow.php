<?php

declare(strict_types=1);

namespace Survos\LinguaBundle\Workflow;

use Survos\BabelBundle\Entity\Base\StrTranslationBase;
use Survos\WorkflowExtrasBundle\Attribute\Place as KickoffPlace;
use Survos\WorkflowMessengerBundle\Attribute\Transition as AsyncTransition;
use Symfony\Component\Workflow\Attribute\AsWorkflow;
use Symfony\Component\Workflow\Attribute\Place;
use Symfony\Component\Workflow\Attribute\Transition;
use Symfony\Component\Workflow\WorkflowTrait;

/**
 * Where one babel STR_TR row (a string × target locale) stands in this app's exchange with lingua.
 *
 * The row is babel's; this state is lingua's, so the workflow lives here and the bundle registers it
 * for every app (Symfony 8.2 #[AsWorkflow] on an autoconfigured service). The marking is the row's
 * `marking` column. Inject this class to move rows: it carries the workflow (WorkflowTrait).
 */
#[AsWorkflow(name: self::WORKFLOW_NAME, supports: [StrTranslationBase::class], markingProperty: 'marking')]
final class StrTrWorkflow
{
    use WorkflowTrait;

    public const string WORKFLOW_NAME = 'str_tr';

    /**
     * `next` makes registering a string the only manual step, as with media: rows persisted through
     * the ORM (TermRegistry) are kicked off by workflow-extras on postFlush; rows babel writes with raw
     * SQL are announced by its StringsRegisteredEvent and kicked off by StrTrDispatchListener.
     */
    #[KickoffPlace(description: 'registered; nothing sent to lingua yet', initial: true, next: [self::TRANSITION_DISPATCH])]
    public const string PLACE_NEW = 'new';

    #[Place(description: 'handed to lingua; waiting for its answer')]
    public const string PLACE_DISPATCHED = 'dispatched';

    #[Place(description: 'text received')]
    public const string PLACE_TRANSLATED = 'translated';

    #[Place(description: 'lingua could not translate it')]
    public const string PLACE_FAILED = 'failed';

    // No "stale": a row is keyed by the hash of its source text, so changed text is a new row.

    /**
     * Hand the row to lingua. Async on `lingua.dispatch`, like media.dispatch: a worker collects up to
     * BATCH requests and StrTrDispatchListener sends them in one request per (source, target, engine).
     * Applying it directly (lingua:push, pull) stays synchronous and sends nothing by itself.
     */
    #[AsyncTransition(from: self::PLACE_NEW, to: self::PLACE_DISPATCHED, async: true, transport: self::TRANSPORT, batch: self::BATCH)]
    public const string TRANSITION_DISPATCH = 'dispatch';

    public const string TRANSPORT = 'lingua.dispatch';
    public const int BATCH = 500;

    /** Lingua's answer arrived. */
    #[Transition(from: self::PLACE_DISPATCHED, to: self::PLACE_TRANSLATED)]
    public const string TRANSITION_TRANSLATE = 'translate';

    #[Transition(from: self::PLACE_DISPATCHED, to: self::PLACE_FAILED)]
    public const string TRANSITION_FAIL = 'fail';

    /** Send it again. */
    #[Transition(from: self::PLACE_FAILED, to: self::PLACE_NEW)]
    public const string TRANSITION_RETRY = 'retry';

    /**
     * Text arrived for this row: walk it to "translated" through the graph rather than jump.
     * A row still "new" (pull, or lingua answering from its cache) is dispatched first; a "failed" one
     * is retried first. Returns false when the row cannot get there (already translated).
     */
    public function arrive(object $row): bool
    {
        foreach ([self::TRANSITION_RETRY, self::TRANSITION_DISPATCH, self::TRANSITION_TRANSLATE] as $transition) {
            if ($this->can($row, $transition)) {
                $this->apply($row, $transition);
            }
        }

        return self::PLACE_TRANSLATED === $row->marking;
    }
}
