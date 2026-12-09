<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * One round of the repair of a group (C2-W-088, C2-W-089, C2-W-125), a port of the round part of carve-js write.ts:
 * `settle` with the filters it runs on the check of the round (`dropIdleTrial`, `deferRepairs`, `extendForms`, ...),
 * the trial tests that write the group again (`isAsked`, `retestTrials`) and `applyChanges`. The pass layer of
 * write-passes.ts is not ported yet: a round runs as the first pass, which reads no switch and keeps no trial log.
 *
 * @phpstan-type Texts array<int, \MarkupCarve\Carve\Writer\Check\Node>
 * @phpstan-type Starts list<array{\MarkupCarve\Carve\Writer\Check\Node, int}>
 * @phpstan-type Saved array{escapes: array<int, list<int>>, escaped: Texts, lines: list<string>, starts: Starts}
 *
 * @internal
 */
final class Round
{
    use RoundRules1;
    use RoundRules2;
    use RoundRules3;

    /**
     * @var int The trials a pass tests together at most: the subsets grow as 2^n (write-passes.ts `MAX_RETESTED_TRIALS`).
     */
    public const MAX_RETESTED_TRIALS = 8;

    /**
     * @var list<string> C2-W-016: the inline leaves whose later lines are lines of the leaf.
     */
    private const LINE_LEAVES = ['code', 'literal_inline', 'math', 'raw_inline', 'comment', 'critic_comment'];

    /**
     * @var int The nesting of inline nodes stays under the depth cap of the parser.
     */
    private const MAX_LEAF_DEPTH = 200;

    public function __construct(private readonly Check $c)
    {
    }
}
