<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\Caption;
use Djot\Node\Block\Heading;
use Djot\Node\Block\Paragraph;
use Djot\Node\Block\Table;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\SoftBreak;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * carve#7228: Djot soft-break whitespace that native Carve source cannot spell is dropped and reported.
 *
 * @internal
 */
final class DjotWhitespaceLoss
{
    /**
     * A source with no attributes or space before a line feed cannot hold an unspellable Djot break run.
     */
    public static function mayLose(string $input): bool
    {
        return str_contains($input, '{') || preg_match('/[ \t][\r\n]/', $input) === 1;
    }

    /**
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public static function losses(Node $root, DjotBlockParser $parser): array
    {
        $losses = [];
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            $children = $node instanceof Image ? $parser->imageChildren($node) : $node->getChildren();
            self::reportRuns(
                $children,
                $losses,
                $node instanceof Paragraph || $node instanceof Heading || $node instanceof Caption,
            );
            for ($index = count($children) - 1; $index >= 0; $index--) {
                $pending[] = $children[$index];
            }
            if ($node instanceof Table && $node->getCaption() !== null) {
                $pending[] = $node->getCaption();
            }
        }

        return $losses;
    }

    /**
     * @param array<\Djot\Node\Node> $children
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses
     * @param bool $blockEdges
     */
    private static function reportRuns(array $children, array &$losses, bool $blockEdges): void
    {
        $count = count($children);
        for ($at = 0; $at < $count;) {
            if (!$children[$at] instanceof SoftBreak) {
                $at++;

                continue;
            }
            $start = $at;
            while ($at < $count && $children[$at] instanceof SoftBreak) {
                $at++;
            }
            $message = self::message($children, $start, $at, $blockEdges);
            if ($message !== null) {
                $losses[] = new Diagnostic(
                    new RecordCode(
                        'import-whitespace-normalized',
                    ),
                    Severity::Hint,
                    Channel::RenderLoss,
                    $message,
                    foreignType: 'djot',
                );
            }
        }
    }

    /**
     * @param array<\Djot\Node\Node> $children
     * @param int $start
     * @param int $end
     * @param bool $blockEdges
     */
    private static function message(array $children, int $start, int $end, bool $blockEdges): ?string
    {
        $previous = $children[$start - 1] ?? null;
        if ($previous instanceof Text && preg_match('/[ \t]$/', $previous->getContent()) === 1) {
            return 'Djot plain space before a soft break removed';
        }
        if ($blockEdges && $start === 0) {
            return 'Djot leading soft break removed';
        }
        if ($end > $start + 1) {
            return 'Djot extra soft break removed';
        }
        if ($blockEdges && self::blankToEnd($children, $end)) {
            return 'Djot trailing soft break removed';
        }

        return null;
    }

    /**
     * djot.js drops the blank text an attribute line leaves at the end of a block; the library keeps it as a node.
     *
     * @param array<\Djot\Node\Node> $children
     * @param int $from
     */
    private static function blankToEnd(array $children, int $from): bool
    {
        $count = count($children);
        for ($at = $from; $at < $count; $at++) {
            $node = $children[$at];
            if (!$node instanceof Text || trim($node->getContent(), " \t") !== '') {
                return false;
            }
        }

        return true;
    }
}
