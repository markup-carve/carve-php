<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Writer\NodeRead;

/**
 * C2-W-146: the keys of the abbreviations without a definition. Such a key reads back as text, but takes no escape, so an
 * escape the lint round places in it is taken back.
 *
 * @internal
 */
final readonly class LostKeys
{
    /**
     * @var array<string, list<string>> The keys by the path of their top-level block.
     */
    private array $keys;

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses
     */
    public function __construct(AstNode $tree, array $losses)
    {
        $read = new NodeRead();
        $keys = [];
        foreach ($losses as $loss) {
            if ($loss->knownCode() !== DiagnosticCode::StructureUnspellable || $loss->path === null) {
                continue;
            }
            $steps = array_slice(explode('/', $loss->path), 1);
            $node = $tree;
            foreach ($steps as $step) {
                $node = $node === null ? null : $read->step($node, $step);
            }
            if ($node instanceof Abbreviation && strpbrk($node->key, '*/_~=|<{:^') !== false) {
                $keys['/' . implode('/', array_slice($steps, 0, 2))][] = $node->key;
            }
        }
        $this->keys = $keys;
    }

    /**
     * `$escaped` without the backslashes that `$source`, the same block before the round, does not have in a lost key.
     */
    public function bare(string $block, string $source, string $escaped): string
    {
        $inKey = $this->places($this->keys[$block] ?? [], $source);
        if ($inKey === []) {
            return $escaped;
        }
        $out = '';
        $at = 0;
        for ($to = 0, $length = strlen($escaped); $to < $length; $to++) {
            $char = $escaped[$to];
            $old = $source[$at] ?? '';
            if ($char === $old) {
                $at++;
            } elseif ($char !== Atom::ESCAPE) {
                // The padding of an aligned table moved with the escapes (C2-W-068).
                return $escaped;
            } elseif (isset($inKey[$at])) {
                continue;
            }
            $out .= $char;
        }

        return $out;
    }

    /**
     * The keys stand in the source in this order. One whose first and last possible place are the same stands there; any
     * other could be a text with the same characters, which keeps its escapes.
     *
     * @param list<string> $keys
     * @param string $source
     *
     * @return array<int, true> The offsets in `$source` that a lost key takes.
     */
    private function places(array $keys, string $source): array
    {
        $first = [];
        $at = 0;
        foreach ($keys as $index => $key) {
            $found = strpos($source, $key, $at);
            if ($found === false) {
                return [];
            }
            $first[$index] = $found;
            $at = $found + strlen($key);
        }
        $places = [];
        $end = strlen($source);
        for ($index = count($keys) - 1; $index >= 0; $index--) {
            $size = strlen($keys[$index]);
            $end = $this->lastBefore($source, $keys[$index], $end);
            for ($i = $first[$index]; $end === $first[$index] && $i < $end + $size; $i++) {
                $places[$i] = true;
            }
        }

        return $places;
    }

    /**
     * The last place of `$key` that ends at or before `$end`. The caller knows that there is one.
     */
    private function lastBefore(string $source, string $key, int $end): int
    {
        return (int)strrpos($source, $key, $end - strlen($key) - strlen($source));
    }
}
