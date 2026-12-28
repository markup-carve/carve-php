<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use RuntimeException;

/**
 * C2-B-225: whether a raw block has a fence. One without is written as text.
 *
 * @internal
 */
final readonly class RawFence
{
    /**
     * A run of backticks, a comment in braces, a line comment or a comment fence, and a div fence. The backslashes in front
     * of the first two can already escape them.
     *
     * @var string
     */
    private const OPENERS = '/(?<!\\\\)(?<slashes>\\\\*+)(?<mark>`+|\{%)|(?:^|[ \t])\K(?<mark>%%)|^[ \t]*+\K(?<mark>:::)/mJ';

    /**
     * @var string
     */
    private const PUNCTUATION = '!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~';

    /**
     * Whether `$node` is a raw block with a format that opens no raw fence.
     */
    public function isText(Node $node): bool
    {
        if (!$node instanceof RawBlock) {
            return false;
        }
        $opener = explode("\n", str_repeat(Shape::TICK, Shape::CODE_MIN) . Shape::RAW_FORMAT . $node->format)[0];

        return LineShapes::codeFence($opener, 0, strlen($opener))?->raw === null;
    }

    /**
     * The lines of `$source` with a backslash at each opener, so that nothing in it takes in the text or the blocks behind.
     *
     * @throws \RuntimeException
     *
     * @return array<string>
     */
    public function textLines(string $source): array
    {
        preg_match_all('/`+/', $source, $found);
        $lengths = array_flip(array_map(strlen(...), $found[0]));
        // A run that is escaped throughout reads as runs of one.
        if (array_filter(array_keys($lengths), static fn (int $length): bool => isset($lengths[$length - 1])) !== []) {
            $lengths[1] = 0;
        }
        $escaped = preg_replace_callback(self::OPENERS, fn ($match): string => $this->escaped($match, $lengths), $source);
        if ($escaped === null) {
            throw new RuntimeException('The openers of a raw block written as text have no match: ' . preg_last_error_msg());
        }

        $lines = explode("\n", $escaped);
        $isFirst = false;
        foreach ($lines as $at => $line) {
            $lines[$at] = $isFirst ? $this->paragraphLead($line) : $line;
            $isFirst = trim($line, " \t\r") === '';
        }

        return $lines;
    }

    /**
     * @param array<string> $match A match of `OPENERS`.
     * @param array<int, int> $lengths The lengths of the backtick runs, as keys.
     */
    private function escaped(array $match, array $lengths): string
    {
        ['slashes' => $slashes, 'mark' => $mark] = $match;
        $escape = strlen($slashes) % 2 === 1 ? '' : Atom::ESCAPE;
        $isPaired = isset($lengths[strspn($mark, Atom::TICK) - 1]);

        return $slashes . $escape . ($isPaired ? implode(Atom::ESCAPE, str_split($mark)) : $mark);
    }

    /**
     * C2-W-092: `$line`, the first one behind a blank line, with a backslash where it opens another block than a paragraph.
     */
    private function paragraphLead(string $line): string
    {
        $lead = strspn($line, " \t");
        $text = substr($line, $lead);
        if (!Blocks::mayOpenBlock($text) || Blocks::blocksOf($text . "\n")->firstIsParagraph([])) {
            return $line;
        }
        // An ordered marker takes the backslash at its delimiter.
        $at = $lead + strcspn($text, self::PUNCTUATION);

        return substr($line, 0, $at) . Atom::ESCAPE . substr($line, $at);
    }
}
