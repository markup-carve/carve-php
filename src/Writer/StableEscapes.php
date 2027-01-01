<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * C2-W-003, C2-W-166: a loss elsewhere in the document can leave a block with the escapes of a fallback, which the next write
 * replaces. A block or a line of a line block without a loss takes the form of that write where only backslashes and braces
 * differ.
 *
 * @internal
 */
final readonly class StableEscapes
{
    /**
     * @var string
     */
    private const MARKS = Atom::ESCAPE . '{}';

    public function __construct(private NodeRead $read)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Writer\ReadWrite $spelled
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\Document): \MarkupCarve\Carve\Writer\WriteResult $write
     */
    public function in(Document $tree, ReadWrite $spelled, Closure $write): WriteResult
    {
        $written = $spelled->result;
        $source = $written->source;
        if ($written->diagnostics === [] || !str_contains($source, Atom::ESCAPE)) {
            return $written;
        }
        $read = $spelled->source();
        $places = count($read->children) === count($tree->children) ? $this->places($read, $source) : [];
        $open = [];
        foreach ($this->withoutLosses($places, $written) as $path => $place) {
            if (str_contains($place[1], Atom::ESCAPE)) {
                $open[$path] = $place;
            }
        }
        if ($open === []) {
            return $written;
        }
        $chosen = [];
        $at = [];
        foreach ($read->children as $index => $block) {
            $path = '/children/' . $index;
            $isOpen = isset($open[$path]) || ($block instanceof LineBlock && $this->holdsPlace($open, $path, $block));
            if ($block instanceof Node && ($isOpen || $this->isDefinition($block))) {
                $at['/children/' . count($chosen)] = $path;
                $chosen[] = $block;
            }
        }
        $next = $write($this->read->document($chosen));
        if ($next->diagnostics !== []) {
            return $written;
        }
        $changed = $source;
        $settled = $this->places((new ReadbackParse())->tree($next->source, true), $next->source);
        foreach (array_reverse($settled, true) as $path => [, $form]) {
            $block = implode('/', array_slice(explode('/', $path), 0, 3));
            $place = $open[($at[$block] ?? '') . substr($path, strlen($block))] ?? null;
            if ($place !== null && $place[1] !== $form && $this->letters($place[1]) === $this->letters($form)) {
                $changed = substr_replace($changed, $form, $place[0], strlen($place[1]));
            }
        }

        return $changed !== $source && $this->read->equal($read, (new ReadbackParse())->tree($changed, true))
            ? new WriteResult($changed, $written->diagnostics) : $written;
    }

    /**
     * @param array<string, array{int, string}> $places
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     *
     * @return array<string, array{int, string}>
     */
    private function withoutLosses(array $places, WriteResult $written): array
    {
        foreach ($written->diagnostics as $entry) {
            $path = (string)$entry->path;
            $steps = explode('/', $path);
            // A loss of a block or of the document covers each line in it.
            if (count($steps) < 5) {
                $places = array_filter(
                    $places,
                    static fn (string $place): bool => !str_starts_with($place . '/', $path . '/'),
                    ARRAY_FILTER_USE_KEY,
                );
            }
            unset($places[implode('/', array_slice($steps, 0, 3))], $places[implode('/', array_slice($steps, 0, 5))]);
        }

        return $places;
    }

    /**
     * @param array<string, array{int, string}> $places
     * @param string $path
     * @param \MarkupCarve\Carve\Ast\Node\LineBlock $block
     */
    private function holdsPlace(array $places, string $path, LineBlock $block): bool
    {
        foreach (array_keys($block->children) as $at) {
            if (isset($places[$path . '/children/' . $at])) {
                return true;
            }
        }

        return false;
    }

    private function isDefinition(Node $node): bool
    {
        return $node instanceof LinkReferenceDefinition || $node instanceof Footnote || $node instanceof AbbreviationDef;
    }

    private function letters(string $form): string
    {
        return str_replace(str_split(self::MARKS), '', $form);
    }

    /**
     * The place and the source of each block, or of each line of a line block, by path.
     *
     * @return array<string, array{int, string}>
     */
    private function places(Document $read, string $source): array
    {
        $places = [];
        $end = 0;
        foreach ($read->children as $at => $block) {
            $path = '/children/' . $at;
            $start = $end + strspn($source, "\n", $end);
            $end = max($start, ($block instanceof Node ? $this->read->offsets($block) : null)[1] ?? $start);
            if (!$block instanceof LineBlock) {
                $places[$path] = [$start, substr($source, $start, $end - $start)];

                continue;
            }
            foreach ($block->children as $line => $content) {
                [$from, $to] = $this->read->offsets($content) ?? [$start, $start];
                $places[$path . '/children/' . $line] = [$from, substr($source, $from, $to - $from)];
            }
        }

        return $places;
    }
}
