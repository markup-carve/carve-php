<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-077, C2-B-169 (CC-8698): a part of a continued cell starts behind the pipe the table parser separates cells at.
 */
final class CellPipesInLabel7731Test extends TestCase
{
    /**
     * @param string $source
     * @param array<string> $comments The source of each comment the rule reports.
     */
    #[TestWith(["| a |\n+ [x [^`|`]][k %% b] |\n", ['%% b]']])]
    #[TestWith(["| a |\r\n+ [x [^`|`]][k %% b] |\r\n", ['%% b]']])]
    #[TestWith(["> | a |\n> + [x [^`|`]][k %% b] |\n", ['%% b]']])]
    #[TestWith(["| [x [^`|`]][k %% b] |\n+ a |\n", ['%% b]']])]
    #[TestWith(["[^`]: | [x [^`|`]][k %% b] |\n  + a |\n", ['%% b]']])]
    #[TestWith(["| a | c |\n+ [x][k %% b] | [y][k %% d] |\n", ['%% b]', '%% d]']])]
    #[TestWith(["| a | c |\n+ [x | y][k %% b] |\n", []])]
    #[TestWith(["| a | c |\n+ `[x | y][k %% b]` |\n", []])]
    #[TestWith(["| a |\n+ [x \\| y][k %% b] |\n", ['%% b]']])]
    public function testCommentsInLabels(string $source, array $comments): void
    {
        $found = [];
        foreach (Carve::lint($source) as $entry) {
            if ($entry->code->value === 'comment-in-reference-label' && $entry->range !== null) {
                $found[] = trim(substr($source, $entry->range->startOffset, $entry->range->endOffset - $entry->range->startOffset));
            }
        }

        self::assertSame($comments, $found);
    }
}
