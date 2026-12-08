<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Layout\Layout;

/**
 * C2-W-144: the blank lines below a next-line control comment are left out where the tree reads back the same and no
 * comment comes to suppress a line it did not suppress in the source of the tree.
 *
 * @internal
 */
final class ControlLines
{
    /**
     * @var string
     */
    private const CONTROL = '/%% carve-lint-disable-next-line(?![^ ,])/';

    /**
     * @var string
     */
    private const BLANK = '/^[ \t>]*\r?$/';

    /**
     * C2-B-215: the keyword starts the comment, and the comment ends or a space or a comma follows it.
     *
     * @var string
     */
    private const CONTROL_VALUE = '/^carve-lint-disable-next-line(?![^ ,])/';

    /**
     * The parse work of the check, as a multiple of the document length, so that it stays linear.
     *
     * @var int
     */
    private const BUDGET = 16;

    private NodeRead $read;

    private function __construct()
    {
        $this->read = new NodeRead();
    }

    /**
     * The source of a layout record; none where it holds the bytes of a base64 input (C2-L-056).
     *
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     *
     * @return string|null
     */
    public static function source(?Layout $layout): ?string
    {
        return $layout?->text();
    }

    /**
     * A control comment that suppressed a line of `$original`, the source of the tree, is written directly above the
     * next line, and one that suppressed nothing keeps a blank line below it, where the tree reads back the same.
     *
     * @param string $written
     * @param string|null $original
     * @param array<mixed> $extensions
     *
     * @return string
     */
    public static function keepAbove(string $written, ?string $original, array $extensions): string
    {
        if (!str_contains($written, 'carve-lint-disable-next-line')) {
            return $written;
        }

        return (new self())->keep($written, $original, $extensions);
    }

    /**
     * @param string $written
     * @param string|null $original
     * @param array<mixed> $extensions
     *
     * @return string
     */
    private function keep(string $written, ?string $original, array $extensions): string
    {
        $live = [];
        $tree = $this->parsed($written, $extensions);
        if ($original === null) {
            $live = array_fill(0, count($this->controls($tree)), true);
        } else {
            $authored = explode("\n", $original);
            foreach ($this->controls($this->parsed($original, $extensions)) as $comment) {
                $live[] = $this->suppressesBelow($comment, $authored);
            }
        }

        return $this->restoreBlanks($this->dropBlanks($written, $tree, $live, $extensions), $tree, $live, $extensions);
    }

    /**
     * Leaves out the blank lines below each control comment of `$live` that suppressed a line of the source.
     *
     * @param string $written
     * @param array<string, mixed> $tree
     * @param array<int, bool> $live
     * @param array<mixed> $extensions
     *
     * @return string
     */
    private function dropBlanks(string $written, \MarkupCarve\Carve\Ast\Node|array $tree, array $live, array $extensions): string
    {
        $lines = explode("\n", $written);
        $below = [];
        foreach ($this->controls($tree) as $index => $comment) {
            $end = $this->read->endLine($comment);
            if (($live[$index] ?? false) && is_int($end)) {
                $below[$end] = true;
            }
        }
        $spans = array_values(array_filter(
            $this->blanksBelowControls($lines),
            static fn (array $span): bool => isset($below[$span[0]]),
        ));
        if ($spans === []) {
            return $written;
        }
        $budget = self::BUDGET * strlen($written);
        $holds = function (string $candidate) use (&$budget, $tree, $live, $extensions): bool {
            $budget -= strlen($candidate);

            return $this->sameControls($candidate, $tree, $live, $extensions);
        };
        $all = $this->without($lines, $spans);
        if ($holds($all)) {
            return $all;
        }
        $taken = [];
        foreach ($spans as $span) {
            if ($budget <= 0) {
                break;
            }
            if ($holds($this->without($lines, [...$taken, $span]))) {
                $taken[] = $span;
            }
        }

        return $this->without($lines, $taken);
    }

    /**
     * Puts a blank line below each control comment that suppressed nothing in the source and would now.
     *
     * @param string $written
     * @param array<string, mixed> $tree
     * @param array<int, bool> $live
     * @param array<mixed> $extensions
     *
     * @return string
     */
    private function restoreBlanks(string $written, \MarkupCarve\Carve\Ast\Node|array $tree, array $live, array $extensions): string
    {
        if (!in_array(false, $live, true)) {
            return $written;
        }
        $lines = explode("\n", $written);
        $at = [];
        foreach ($this->controls($this->parsed($written, $extensions)) as $index => $comment) {
            $end = $this->read->endLine($comment);
            if (($live[$index] ?? true) === false && is_int($end) && $this->suppressesBelow($comment, $lines)) {
                $at[$end] = true;
            }
        }
        if ($at === []) {
            return $written;
        }
        $out = [];
        foreach ($lines as $index => $line) {
            if (isset($at[$index])) {
                // The blank line keeps the quote marks of the comment line, so that it stays inside the quote.
                preg_match('/^(?:[ \t]*>)*/', $lines[$index - 1], $marks);
                $out[] = $marks[0] ?? '';
            }
            $out[] = $line;
        }
        $candidate = implode("\n", $out);

        return $this->sameControls($candidate, $tree, $live, $extensions) ? $candidate : $written;
    }

    /**
     * Whether `$candidate` reads back as `$tree` and gives no control comment a line it did not suppress.
     *
     * @param string $candidate
     * @param array<string, mixed> $tree
     * @param array<int, bool> $live
     * @param array<mixed> $extensions
     *
     * @return bool
     */
    private function sameControls(string $candidate, \MarkupCarve\Carve\Ast\Node|array $tree, array $live, array $extensions): bool
    {
        $parsed = $this->parsed($candidate, $extensions);
        $actual = $this->read->childList($tree);
        $expected = $this->read->childList($parsed);
        if (count($actual) !== count($expected)) {
            return false;
        }
        foreach ($actual as $at => $block) {
            if (!$this->read->equal($block, $expected[$at])) {
                return false;
            }
        }
        $lines = explode("\n", $candidate);
        $controls = $this->controls($parsed);
        if (count($controls) !== count($live)) {
            return false;
        }
        foreach ($controls as $index => $comment) {
            if (!($live[$index] ?? false) && $this->suppressesBelow($comment, $lines)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The runs of blank lines, as line ranges, that stand directly below a next-line control comment.
     *
     * @param array<int, string> $lines
     *
     * @return array<int, array{int, int}>
     */
    private function blanksBelowControls(array $lines): array
    {
        $spans = [];
        $count = count($lines);
        for ($at = 0; $at + 1 < $count; $at++) {
            if (preg_match(self::CONTROL, $lines[$at]) !== 1 || preg_match(self::BLANK, $lines[$at + 1]) !== 1) {
                continue;
            }
            $end = $at + 1;
            while ($end < $count && preg_match(self::BLANK, $lines[$end]) === 1) {
                $end++;
            }
            if ($end < $count - 1) {
                $spans[] = [$at + 1, $end];
            }
            $at = $end - 1;
        }

        return $spans;
    }

    /**
     * @param array<int, string> $lines
     * @param array<int, array{int, int}> $spans
     *
     * @return string
     */
    private function without(array $lines, array $spans): string
    {
        $dropped = [];
        foreach ($spans as [$from, $to]) {
            for ($index = $from; $index < $to; $index++) {
                $dropped[$index] = true;
            }
        }
        $kept = [];
        foreach ($lines as $index => $line) {
            if (!isset($dropped[$index])) {
                $kept[] = $line;
            }
        }

        return implode("\n", $kept);
    }

    /**
     * The decoded tree of `$source`, with positions.
     *
     * @param string $source
     * @param array<mixed> $extensions
     *
     * @return array<string, mixed>
     */
    private function parsed(string $source, array $extensions): array
    {
        $options = $extensions === [] ? [] : ['extensions' => $extensions];

        return TreeEncoder::decodedWithPositions(Engine::parse($source, $options), $source, kinds: true);
    }

    /**
     * The next-line control comments of a tree, in a fixed order of its nodes.
     *
     * @param mixed $node
     * @param array<int, array<mixed>> $found
     *
     * @return array<int, array<mixed>>
     */
    private function controls(mixed $node, array $found = []): array
    {
        if (!is_array($node)) {
            return $found;
        }
        if (
            $this->read->is($node, NodeType::Comment) && $this->read->form($node) === 'line'
            && $this->read->string($node, 'value') !== null
            && preg_match(self::CONTROL_VALUE, $this->read->value($node)) === 1
        ) {
            $found[] = $node;
        }
        $keys = array_keys($node);
        if (!array_is_list($node)) {
            sort($keys, SORT_STRING);
        }
        foreach ($keys as $key) {
            if ($key !== 'pos') {
                $found = $this->controls($node[$key], $found);
            }
        }

        return $found;
    }

    /**
     * Whether the line below `$comment` holds content, so that the comment suppresses findings on it.
     *
     * @param array<mixed> $comment
     * @param array<int, string> $lines
     *
     * @return bool
     */
    private function suppressesBelow(array $comment, array $lines): bool
    {
        $end = $this->read->endLine($comment);
        if (!is_int($end)) {
            return true;
        }
        $below = $lines[$end] ?? null;

        return $below !== null && preg_match(self::BLANK, $below) !== 1;
    }
}
