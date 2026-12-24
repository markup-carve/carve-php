<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * The passes of the repair of a group (C2-W-089, C2-W-005, C2-W-088, C2-W-125), a port of carve-js write.ts
 * `repairGroup` to `finishRounds`: the rounds run by kind first, then with the closer kinds, by the reported openers
 * only, with the whole-tree trials, and last by openers again, each through the pass memo (`PassMemo`). The pair
 * rounds of C2-W-146 run around them. Not ported yet: the star and note cases of `prunableOpener`.
 *
 * @internal
 */
final class Passes
{
    use PassesRules1;
    use PassesRules2;
    use PassesStageB;
    use PassesJoinedSigns;
    use PassesPendingNotes;
    use PassesStageBRescue;
    use PassesStageBCapped;
    use PassesStageBNest;
    use PassesStageBWalk;
    use PassesStageBLosses;
    use PassesStageBNotes;

    /**
     * @var int The rounds of one pass at most (carve-js `history.rounds > 8192`).
     */
    private const MAX_ROUNDS = 8192;

    /**
     * @var int The repair keys a pass remembers to see a repeated round (carve-js `history.recent`).
     */
    private const RECENT_KEYS = 16;

    /**
     * @var int
     */
    private const MAX_PAIR_ROUNDS = 64;

    public function __construct(private readonly WriterState $w)
    {
    }
}
