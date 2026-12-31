<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Walk;

/**
 * C2-W-138: source spans for both renderers, independent of the path of the use.
 *
 * @internal
 */
final class DeniedRanges
{
    /**
     * The first definition of each key, by the included file it stands in; '' is the document. Null until it is read.
     *
     * @var array<string, array<string, \MarkupCarve\Carve\Diagnostics\ByteRange>>|null
     */
    private ?array $definitions = null;

    /**
     * Whether the definitions of the included files are read too.
     */
    private bool $walked = false;

    /**
     * @var array<string, array<string, \MarkupCarve\Carve\Diagnostics\ByteRange|null>>
     */
    private array $destinations = [];

    public function __construct(private readonly Document|Node $doc)
    {
    }

    /**
     * The link definition of `$key` in the source, or in the included file `$file`, or null.
     */
    public function definition(?string $key, ?string $file = null): ?ByteRange
    {
        if ($key === null) {
            return null;
        }
        if ($this->definitions === null || ($file !== null && !$this->walked)) {
            $this->definitions = [];
            $this->walked = $file !== null;
            $this->index($this->walked ? $this->nodes() : $this->doc->children ?? []);
        }

        return $this->definitions[$file ?? ''][$key] ?? null;
    }

    /**
     * The nodes a definition can be among: an include can stand in any container.
     *
     * @return iterable<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Node>
     */
    private function nodes(): iterable
    {
        if ($this->doc instanceof Document) {
            yield from $this->blocks($this->doc);

            return;
        }
        $stack = [$this->doc];
        while ($stack !== []) {
            $node = array_pop($stack);

            yield $node;

            array_push($stack, ...array_reverse(Walk::allKids($node)));
        }
    }

    /**
     * @return iterable<\MarkupCarve\Carve\Ast\Node>
     */
    private function blocks(Document $doc): iterable
    {
        $walker = new NodeWalker($doc);
        $stack = [$doc];
        while ($stack !== []) {
            $node = array_pop($stack);

            yield $node;

            if (!$node instanceof Paragraph && !$node instanceof Heading) {
                array_push($stack, ...array_reverse($walker->children($node)));
            }
        }
    }

    /**
     * @param iterable<object> $nodes
     */
    private function index(iterable $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof LinkReferenceDefinition && $node->pos !== null) {
                $range = new ByteRange($node->pos->startOffset, $node->pos->endOffset);
                $this->definitions[$node->pos->file ?? ''][$node->key] ??= $range;
            }
            if ($node instanceof Node && $node->kind === NodeType::LinkReferenceDefinition && $node->start >= 0) {
                $key = $node->f['key'] ?? null;
                if (is_string($key)) {
                    $this->definitions[$node->file ?? ''][$key] ??= new ByteRange($node->start, $node->end);
                }
            }
        }
    }

    /**
     * @param string $source
     * @param string|null $key
     * @param array<string, string|int> $slots
     * @param int $end
     * @param int $start
     * @param string|null $file The included file whose text `$source` is.
     */
    public function locate(string $source, ?string $key, array $slots, int $start, int $end, ?string $file = null): ?ByteRange
    {
        $definition = $this->definition($key, $file);
        if (isset($slots['attribute'])) {
            $range = $this->attribute($source, $slots, $start, $end);
            if ($range !== null || $definition === null) {
                return $range;
            }

            return $this->attribute($source, $slots, $definition->startOffset, $definition->endOffset);
        }
        if ($key === null || $definition === null) {
            return null;
        }
        if (!array_key_exists($key, $this->destinations[$file ?? ''] ?? [])) {
            $this->destinations[$file ?? ''][$key] = $this->destination($source, $definition);
        }

        return $this->destinations[$file ?? ''][$key];
    }

    private function destination(string $source, ByteRange $definition): ?ByteRange
    {
        $text = substr($source, $definition->startOffset, $definition->endOffset - $definition->startOffset);
        if (!preg_match('/^[ \t>]*\[/m', $text, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $close = LineShapes::labelEnd($text, $match[0][1] + strlen($match[0][0]), strlen($text));
        if ($close < 0 || ($text[$close + 1] ?? '') !== ':') {
            return null;
        }
        $at = $close + 2 + strspn($text, ' ', $close + 2);
        $start = $definition->startOffset + $at;

        return new ByteRange($start, $start + strcspn($text, " \t\r\n", $at));
    }

    /**
     * @param string $source
     * @param array<string, string|int> $slots
     * @param int $end
     * @param int $start
     */
    private function attribute(string $source, array $slots, int $start, int $end): ?ByteRange
    {
        $text = substr($source, $start, $end - $start);
        $range = null;
        foreach ((new WrittenAttributes($text))->of((string)$slots['attribute'], (string)$slots['value']) as $place) {
            if ($place->value !== null) {
                $range = new ByteRange(
                    $start + $this->rawOffset($text, $place->value, (int)$slots['offset']),
                    $start + $this->rawOffset($text, $place->value, (int)$slots['end']),
                );
            }
        }

        return $range;
    }

    private function rawOffset(string $text, int $at, int $length): int
    {
        for ($i = 0; $i < $length; $i++, $at++) {
            if ($text[$at] === '\\' && ctype_punct($text[$at + 1])) {
                $at++;
            }
        }

        return $at;
    }
}
