<?php

declare(strict_types=1);

namespace Survos\LinguaBundle\Command;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Survos\BabelBundle\Entity\Str as BabelStr;
use Survos\BabelBundle\Entity\StrTranslation as BabelStrTranslation;
use Survos\Lingua\Contracts\Dto\BatchRequest;
use Survos\LinguaBundle\Service\LinguaCall;
use Survos\LinguaBundle\Service\LinguaClient;
use Survos\LinguaBundle\Workflow\StrTrWorkflow;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    'lingua:push',
    'Push translation requests to Lingua. Default: push only untranslated StrTranslation stubs (grouped by locale).',
    help: <<<'HELP'
LINGUA PUSH (Babel-aware)

Default mode (recommended): reads StrTranslation rows with missing text and pushes
translation requests grouped by (source-locale, target-locale). This prevents "extra locales"
from leaking in because targets come from existing TR stubs.

Legacy mode: push ALL Str originals to the specified target locales.

Options:
  --mode=tr     Default. Push from untranslated TR stubs (grouped by locale).
  --mode=str    Legacy. Push all Str originals to targets.
  --targets     Optional: restrict target locales (comma/space separated).
  --batch / -b  Batch size per request (default 200).
HELP
)]
final class LinguaPushBabelCommand
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LinguaClient $linguaClient,
        private readonly StrTrWorkflow $workflow,
        #[Autowire('%kernel.enabled_locales%')] private readonly array $enabledLocales = [],
        private readonly ?\Survos\LinguaBundle\Storage\StorageSelection $storage = null,
    ) {
    }

    /** Apply "dispatch" to the rows lingua accepted: still blank, in this target locale. */
    private function markDispatched(string $trClass, string $targetLocale, array $codes): int
    {
        $codes = array_values(array_filter($codes, static fn ($c) => '' !== (string) $c));
        if ([] === $codes) {
            return 0;
        }
        $n = 0;
        foreach ($this->em->getRepository($trClass)->findBy(['strCode' => $codes, 'targetLocale' => $targetLocale]) as $row) {
            if ($this->workflow->can($row, StrTrWorkflow::TRANSITION_DISPATCH)) {
                $this->workflow->apply($row, StrTrWorkflow::TRANSITION_DISPATCH);
                ++$n;
            }
        }
        $this->em->flush();
        $this->em->clear();

        return $n;
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Mode: "tr" (default, from untranslated StrTranslation) or "str" (legacy, all Str).')]
        string $mode = 'tr',
        #[Option('Target locales filter (comma/space separated). In "tr" mode this restricts which locales are pushed.')]
        ?string $targets = null,
        #[Option('Engine to request (e.g. "lecto"). Default: survos_lingua.engine (LINGUA_ENGINE), else the server default.')]
        ?string $engine = null,
        #[Option('Batch size for Lingua requests.', shortcut: 'b')]
        int $batch = 200,
        #[Option('Hard cap on number of rows considered (0 = no cap).')]
        int $limit = 0,
        #[Option('Queue work on server (alias for --transport=async when not provided).')]
        bool $enqueue = false,
        #[Option('Force dispatch even if cached/already translated (server-dependent).')]
        bool $force = false,
        #[Option('Messenger transport override (e.g. "async").')]
        ?string $transport = null,
        #[Option('Show raw server payload for each batch.')]
        bool $showServer = false,
        #[Option('Fail if any batch reports an error or zero accepted items.')]
        bool $strict = false,
    ): int {
        $mode = strtolower(trim($mode));
        if (!in_array($mode, ['tr', 'str'], true)) {
            $io->error('Invalid --mode. Use "tr" or "str".');

            return Command::INVALID;
        }

        if ($enqueue && null === $transport) {
            $transport = 'async';
        }
        // Each row carries the engine its code asked for (#[Translatable(engine:)], TermRegistry).
        // --engine overrides them all (debugging); rows without one use survos_lingua.engine.
        if (null === $engine && null === $this->linguaClient->defaultEngine) {
            $io->note('Rows that name no engine go to the server default (no --engine, no LINGUA_ENGINE).');
        }

        $targetFilter = $this->parseTargets($targets);

        $io->title('Lingua PUSH: '.($this->linguaClient->baseUri ?? '(no baseUri)'));
        $io->writeln(sprintf('Mode: <info>%s</info>', $mode));
        $io->writeln(sprintf('Batch: <info>%d</info>', $batch));
        if ($limit > 0) {
            $io->writeln(sprintf('Limit: <info>%d</info>', $limit));
        }
        $io->writeln('Transport: <info>'.($transport ?? '(none)').'</info>  Force: <info>'.($force ? 'true' : 'false').'</info>');
        $io->writeln(null !== $engine
            ? 'Engine: <info>'.$engine.'</info> (override for every row)'
            : 'Engine: per row; default <info>'.($this->linguaClient->defaultEngine ?? 'server').'</info>');
        if ([] !== $targetFilter) {
            $io->writeln('Target filter: <info>'.implode(', ', $targetFilter).'</info>');
        }
        if ($strict) {
            $io->writeln('<comment>Strict mode: command will fail on server errors or zero acceptance.</comment>');
        }

        if ($batch < 1 || $limit < 0) {
            throw new \InvalidArgumentException('Batch must be positive and limit nonnegative.');
        }
        if ('str' === $mode && ($store = $this->storage?->duckdb)) {
            $store->ensure($targetFilter ?: $this->enabledLocales);
            $mode = 'tr';
        }

        return 'tr' === $mode
            ? $this->pushFromTrStubs($io, $targetFilter, $engine, $batch, $limit, $transport, $force, $showServer, $strict)
            : $this->pushAllStr($io, $targetFilter, $engine, $batch, $limit, $transport, $force, $showServer, $strict);
    }

    /**
     * Default mode: push from untranslated TR stubs.
     * Uses Babel bundle entities by default, falls back to App overrides if present.
     */
    private function pushFromTrStubs(
        SymfonyStyle $io,
        array $targetFilter,
        ?string $engine,
        int $batch,
        int $limit,
        ?string $transport,
        bool $forceDispatch,
        bool $showServer,
        bool $strict,
    ): int {
        $trClass = null; // set for app storage; markings are moved only there
        if ($store = $this->storage?->duckdb) {
            $rows = $store->pending($targetFilter, $limit);
        } else {
            [$strClass, $trClass] = $this->resolveBabelEntityClasses();

            $em = $this->em;
            $conn = $em->getConnection();

            $mStr = $em->getClassMetadata($strClass);
            $mTr = $em->getClassMetadata($trClass);

            $tStr = $mStr->getTableName();
            $tTr = $mTr->getTableName();

            $strRepo = $em->getRepository($strClass);

            // New schema field names
            $cStrCode = $mStr->getColumnName('code');
            $cSource = $mStr->getColumnName('source');
            $cSrcLoc = $mStr->getColumnName('sourceLocale');

            $cTrStrCode = $mTr->getColumnName('strCode');
            $cTrLoc = $mTr->getColumnName('targetLocale');
            $cTrText = $mTr->getColumnName('text');
            $cTrEngine = $mTr->getColumnName('engine');

            $pf = $conn->getDatabasePlatform();
            $q = static fn (string $id) => $pf->quoteSingleIdentifier($id);

            // A row needs translating when it has no text; engine is not a stub marker.
            $where = sprintf('(%1$s IS NULL OR %1$s = \'\')', $q($cTrText));
            $params = [];
            $types = [];

            if ([] !== $targetFilter) {
                $where .= sprintf(' AND %s IN (:targets)', $q($cTrLoc));
                $params['targets'] = $targetFilter;
                $types['targets'] = ArrayParameterType::STRING;
            }

            $sql = sprintf(
                // str_code rides along so the server can echo it back in the translation.completed
                // webhook. It is OUR key for the string; without it the server can only identify a
                // translation by its own content hash, which is what forces lingua:pull to rebuild
                // a hash→code map on every run.
                'SELECT %1$s.%2$s AS target_locale,
                    %3$s.%4$s AS source_locale,
                    %3$s.%5$s AS original,
                    %3$s.%7$s AS str_code,
                    %1$s.%9$s AS engine
               FROM %1$s
               JOIN %3$s ON %1$s.%6$s = %3$s.%7$s
              WHERE %8$s
              ORDER BY target_locale, source_locale, %3$s.%7$s',
                $q($tTr),
                $q($cTrLoc),
                $q($tStr),
                $q($cSrcLoc),
                $q($cSource),
                $q($cTrStrCode),
                $q($cStrCode),
                $where,
                $q($cTrEngine),
            );

            if ($limit > 0) {
                $sql .= ' LIMIT '.(int) $limit;
            }

            $rows = $conn->executeQuery($sql, $params, $types)->fetchAllAssociative();
        }
        if ([] === $rows) {
            $io->success('No untranslated StrTranslation stubs found (nothing to push).');

            return Command::SUCCESS;
        }

        // Group by (source_locale, target_locale, engine): one request names one engine.
        // Each entry is [text, str_code] rather than a bare string, so the code survives the
        // grouping and chunking and can be sent alongside its text. A parallel array keyed by
        // position would be the same information carried in two places waiting to drift.
        $groups = []; // "src|tgt|engine" => array{src, tgt, engine:?string, texts: list<array{0:string text, 1:string code}>}
        $totalTexts = 0;
        foreach ($rows as $r) {
            $tgt = trim((string) ($r['target_locale'] ?? ''));
            $src = trim((string) ($r['source_locale'] ?? ''));
            $txt = (string) ($r['original'] ?? '');
            $code = (string) ($r['str_code'] ?? '');
            if ('' === $tgt || '' === $src || '' === $txt) {
                continue;
            }
            $rowEngine = '' !== (string) ($r['engine'] ?? '') ? (string) $r['engine'] : null;
            $eng = $engine ?? $rowEngine ?? $this->linguaClient->defaultEngine;
            $key = $tgt.'|'.$src.'|'.($eng ?? '');
            $groups[$key] ??= ['src' => $src, 'tgt' => $tgt, 'engine' => $eng, 'texts' => []];
            $groups[$key]['texts'][] = [$txt, $code];
            ++$totalTexts;
        }
        ksort($groups);

        $io->writeln(sprintf(
            'Found <info>%d</info> untranslated texts across <info>%d</info> (src,target,engine) groups.',
            $totalTexts,
            \count($groups)
        ));

        // Narrate each request while it is in flight. A push of a few thousand strings is
        // mostly time spent waiting on HTTP, and previously printed nothing between section
        // headers, so a slow server and a hung one looked the same. The label is the JSON-RPC
        // method name (translateBatch) or the REST route, so it says what is being asked for.
        $this->linguaClient->onCall = static function (LinguaCall $call) use ($io): void {
            $style = LinguaCall::PHASE_ERROR === $call->phase ? 'error' : 'comment';
            if (LinguaCall::PHASE_START === $call->phase && !$io->isVerbose()) {
                return; // one line per completed call by default; both lines when -v
            }

            $io->writeln(sprintf('  <%s>%s</%s>', $style, $call->describe(), $style));
        };

        $io->writeln(sprintf('Transport: <info>%s</info>', strtoupper($this->linguaClient->protocol)));

        $batches = 0;
        $totalAccepted = 0;
        $totalQueued = 0;
        $totalMissing = 0;
        $totalMarked = 0;
        $hadError = false;

        foreach ($groups as ['src' => $src, 'tgt' => $tgt, 'engine' => $groupEngine, 'texts' => $texts]) {
            $io->section(sprintf('Target %s (from %s) via %s — %d texts', $tgt, $src, $groupEngine ?? 'server default', count($texts)));

            foreach (array_chunk($texts, $batch) as $chunk) {
                $r = $this->sendBatch(
                    $io,
                    $src,
                    [$tgt],
                    array_column($chunk, 0),
                    $groupEngine,
                    $transport,
                    $forceDispatch,
                    $showServer,
                    // NOT filtered: refs are positional with texts, so dropping an empty one
                    // would shift every later ref onto the wrong string. The server ignores
                    // blanks itself (a text with no ref is translated but not subscribed).
                    array_column($chunk, 1),
                );
                ++$batches;

                $totalAccepted += $r['accepted'];
                $totalQueued += $r['queued'];
                $totalMissing += $r['missing'];
                $hadError = $hadError || null !== $r['error'];
                if (null === $r['error'] && null !== $trClass) {
                    $totalMarked += $this->markDispatched($trClass, $tgt, array_column($chunk, 1));
                }
            }
        }

        if (null !== $trClass) {
            $io->writeln(sprintf('Marked <info>%d</info> rows dispatched.', $totalMarked));
        }
        $io->newLine();

        if ($hadError || ($strict && ($totalAccepted + $totalQueued) === 0)) {
            $io->error(sprintf(
                'Push summary: batches=%d, texts=%d, accepted=%d, queued=%d, missing=%d.',
                $batches, $totalTexts, $totalAccepted, $totalQueued, $totalMissing
            ));

            return Command::FAILURE;
        }

        $io->success(sprintf(
            'Push summary: batches=%d, texts=%d, accepted=%d, queued=%d, missing=%d.',
            $batches, $totalTexts, $totalAccepted, $totalQueued, $totalMissing
        ));

        $io->writeln('Then run `lingua:pull` / `lingua:sync:*` to harvest completed translations.');

        return Command::SUCCESS;
    }

    private function pushAllStr(
        SymfonyStyle $io,
        array $targetLocales,
        ?string $engine,
        int $batch,
        int $limit,
        ?string $transport,
        bool $forceDispatch,
        bool $showServer,
        bool $strict,
    ): int {
        [$strClass] = $this->resolveBabelEntityClasses();

        if ([] === $targetLocales) {
            $targetLocales = array_values(array_unique(array_filter(array_map('trim', $this->enabledLocales))));
        }
        if ([] === $targetLocales) {
            $io->error('No target locales resolved. Configure enabled_locales or pass --targets=...');

            return Command::INVALID;
        }

        $io->writeln('Legacy STR mode targets: <info>'.implode(', ', $targetLocales).'</info>');

        $qb = $this->em->createQueryBuilder()
            ->select('s')
            ->from($strClass, 's')
            ->orderBy('s.code');

        if ($limit > 0) {
            $qb->setMaxResults($limit);
        }

        $iter = $qb->getQuery()->toIterable();

        /** @var array<string, list<string>> $textsBySrc */
        $textsBySrc = [];
        /** @var array<string, list<string>> $refsBySrc positionally aligned with $textsBySrc */
        $refsBySrc = [];
        /** @var array<string, int> $countsBySrc */
        $countsBySrc = [];

        $total = 0;
        $batches = 0;

        $totalAccepted = 0;
        $totalQueued = 0;
        $totalMissing = 0;

        $hadError = false;

        foreach ($iter as $str) {
            /** @var object{source:string,sourceLocale?:string,code?:string} $str */
            $original = (string) ($str->source ?? '');
            if ('' === $original) {
                continue;
            }

            $srcLocale = (string) ($str->sourceLocale ?? 'en');
            $textsBySrc[$srcLocale][] = $original;
            $refsBySrc[$srcLocale][] = (string) ($str->code ?? '');
            $countsBySrc[$srcLocale] = ($countsBySrc[$srcLocale] ?? 0) + 1;
            ++$total;

            if ($countsBySrc[$srcLocale] >= $batch) {
                $r = $this->sendBatch($io, $srcLocale, $targetLocales, $textsBySrc[$srcLocale], $engine, $transport, $forceDispatch, $showServer, $refsBySrc[$srcLocale]);
                ++$batches;

                $totalAccepted += $r['accepted'];
                $totalQueued += $r['queued'];
                $totalMissing += $r['missing'];
                $hadError = $hadError || null !== $r['error'];

                $textsBySrc[$srcLocale] = [];
                $refsBySrc[$srcLocale] = [];
                $countsBySrc[$srcLocale] = 0;
            }
        }

        foreach ($textsBySrc as $srcLocale => $texts) {
            if ([] === $texts) {
                continue;
            }

            $r = $this->sendBatch($io, $srcLocale, $targetLocales, $texts, $engine, $transport, $forceDispatch, $showServer, $refsBySrc[$srcLocale] ?? []);
            ++$batches;

            $totalAccepted += $r['accepted'];
            $totalQueued += $r['queued'];
            $totalMissing += $r['missing'];
            $hadError = $hadError || null !== $r['error'];
        }

        $io->newLine();
        if ($hadError || ($strict && ($totalAccepted + $totalQueued) === 0)) {
            $io->error(sprintf(
                'Push summary: batches=%d, texts=%d, accepted=%d, queued=%d, missing=%d.',
                $batches, $total, $totalAccepted, $totalQueued, $totalMissing
            ));

            return Command::FAILURE;
        }

        $io->success(sprintf(
            'Push summary: batches=%d, texts=%d, accepted=%d, queued=%d, missing=%d.',
            $batches, $total, $totalAccepted, $totalQueued, $totalMissing
        ));
        $io->writeln('Then run `lingua:pull` / `lingua:sync:*` to harvest completed translations.');

        return Command::SUCCESS;
    }

    /**
     * Prefer App overrides if present; otherwise use Babel bundle entities.
     *
     * @return array{0:class-string,1:class-string}
     */
    private function resolveBabelEntityClasses(): array
    {
        $appStr = 'App\\Entity\\Str';
        $appTr = 'App\\Entity\\StrTranslation';

        if (class_exists($appStr) && class_exists($appTr)) {
            return [$appStr, $appTr];
        }

        return [BabelStr::class, BabelStrTranslation::class];
    }

    /** @return list<string> */
    private function parseTargets(?string $targets): array
    {
        if (null === $targets || '' === trim($targets)) {
            return [];
        }
        $parts = preg_split('/[,\s]+/', $targets) ?: [];

        return array_values(array_unique(array_filter(array_map('trim', $parts))));
    }

    /**
     * @param list<string> $targets
     * @param list<string> $texts
     *
     * @return array{accepted:int, queued:int, missing:int, error:?string}
     */
    private function sendBatch(
        SymfonyStyle $io,
        string $source,
        array $targets,
        array $texts,
        ?string $engine,
        ?string $transport,
        bool $forceDispatch,
        bool $showServer,
        /*
         * Our own key per text, positionally aligned with $texts (babel `Str.code`).
         *
         * Empty means "do not subscribe" — the batch is still translated and still pullable,
         * it just will not be announced. LinguaClient pairs this with the configured
         * callback_url and omits both when either is missing.
         *
         * @var list<string>
         */
        array $refs = [],
    ): array {
        $count = count($texts);
        if (0 === $count) {
            return ['accepted' => 0, 'queued' => 0, 'missing' => 0, 'error' => null];
        }

        //        $io->writeln('<comment>Outgoing request:</comment>');
        //        $io->writeln(json_encode([
        //            'source' => $source,
        //            'target' => $targets,
        //            'texts'  => $texts,
        //            'engine' => $engine,
        //            'transport' => $transport,
        //            'forceDispatch' => $forceDispatch,
        //        ], JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));

        $io->writeln(sprintf(
            'Sending batch: source=<info>%s</info>, targets=<info>%s</info>, count=<info>%d</info>',
            $source, implode(',', $targets), $count
        ));

        $req = new BatchRequest(
            source: $source,
            target: $targets,
            texts: $texts,
            engine: $engine,
            insertNewStrings: true,
            forceDispatch: $forceDispatch,
            transport: $transport,
            refs: $refs,
        );

        $accepted = 0;
        $queued = 0;
        $missing = 0;
        $errorMsg = null;

        try {
            $raw = $this->linguaClient->requestBatch($req);
            [$resp, $top] = $this->normalizeServerResult($raw);

            $queued = $this->intish($resp['queued'] ?? $top['queued'] ?? 0);
            $missing = $this->countish($resp['missing'] ?? $top['missing'] ?? null);
            $accepted = $this->countish($resp['items'] ?? $top['items'] ?? $resp['sources'] ?? $top['sources'] ?? null);

            $errVal = $resp['error'] ?? $top['error'] ?? null;
            if (null !== $errVal && '' !== $errVal) {
                $errorMsg = $this->stringify($errVal);
            }

            if ($showServer) {
                $io->writeln('<comment>Server payload:</comment>');
                $io->writeln(json_encode($top ?: $resp, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        } catch (\Throwable $e) {
            $errorMsg = $e->getMessage();
        }

        if ($errorMsg) {
            $io->error(sprintf('Batch result: accepted=%d, queued=%d, missing=%d, error=%s', $accepted, $queued, $missing, $errorMsg));
        } else {
            $io->writeln(sprintf('Batch result: accepted=%d, queued=%d, missing=%d', $accepted, $queued, $missing));
        }

        return ['accepted' => $accepted, 'queued' => $queued, 'missing' => $missing, 'error' => $errorMsg];
    }

    /** @return array{0: array, 1: array} */
    private function normalizeServerResult(mixed $raw): array
    {
        if ($raw instanceof \JsonSerializable) {
            $resp = (array) $raw->jsonSerialize();

            return [$resp, $resp];
        }
        if (is_object($raw)) {
            if (method_exists($raw, 'toArray')) {
                $resp = (array) $raw->toArray();

                return [$resp, $resp];
            }
            $resp = get_object_vars($raw);

            return [$resp, $resp];
        }
        if (is_string($raw) && '' !== $raw) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                if (isset($decoded['response']) && is_array($decoded['response'])) {
                    return [$decoded['response'], $decoded];
                }

                return [$decoded, $decoded];
            }

            return [[], ['raw' => $raw]];
        }
        if (is_array($raw)) {
            if (isset($raw['response']) && is_array($raw['response'])) {
                return [$raw['response'], $raw];
            }

            return [$raw, $raw];
        }

        return [[], []];
    }

    private function intish(mixed $v): int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_numeric($v)) {
            return (int) $v;
        }
        if (is_array($v) || $v instanceof \Countable) {
            return (int) count($v);
        }

        return 0;
    }

    private function countish(mixed $v): int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_array($v) || $v instanceof \Countable) {
            return (int) count($v);
        }

        return 0;
    }

    private function stringify(mixed $v): string
    {
        if (is_string($v)) {
            return $v;
        }
        if (is_scalar($v)) {
            return (string) $v;
        }

        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: get_debug_type($v);
    }
}
