<?php

declare(strict_types=1);

namespace Survos\LinguaBundle\Workflow;

/** @deprecated Use {@see StrTrWorkflow}, the registered "str_tr" workflow and its PLACE_/TRANSITION_ constants. */
interface StrTrWorkflowInterface
{
    public const PLACE_NEW = 'new';
    public const PLACE_QUEUED = 'queued';
    public const PLACE_TRANSLATED = 'translated';
    public const PLACE_REVIEW = 'review';

    public const PLACES = [self::PLACE_TRANSLATED, self::PLACE_NEW, self::PLACE_QUEUED];
}
