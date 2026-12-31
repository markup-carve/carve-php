<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Node;

/**
 * C2-W-138: source spans for both renderers, independent of the path of the use.
 *
 * @internal
 */
final class DeniedRanges
{
    /**
     * @var array<string, \MarkupCarve\Carve\Diagnostics\ByteRange>|null
     */
    private ?array $definitions = null;

    /**
     * The destination of each definition, by its start and its file.
     *
     * @var array<string, \MarkupCarve\Carve\Diagnostics\ByteRange|null>
     */
    private array $destinations = [];

    public function __construct(private readonly Document|Node $doc)
    {
    }

    /**
     * The link definition of `$key` in the source, or null.
     */
    public function definition(?string $key): ?ByteRange
    {
        if ($key === null) {
            return null;
        }
        $this->definitions ??= $this->indexDefinitions();

        return $this->definitions[$key] ?? null;
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Diagnostics\ByteRange>
     */
    private function indexDefinitions(): array
    {
        $definitions = [];
        foreach ($this->doc->children ?? [] as $child) {
            if ($child instanceof LinkReferenceDefinition && $child->pos !== null && $child->pos->file === null) {
                $definitions[$child->key] ??= new ByteRange($child->pos->startOffset, $child->pos->endOffset);
            }
            if (
                $child instanceof Node && $child->kind === NodeType::LinkReferenceDefinition
                && $child->file === null && $child->start >= 0
            ) {
                $key = $child->f['key'] ?? null;
                if (is_string($key)) {
                    $definitions[$key] ??= new ByteRange($child->start, $child->end);
                }
            }
        }

        return $definitions;
    }

    /**
     * @param string $source
     * @param string|null $key
     * @param array<string, string|int> $slots
     * @param int $end
     * @param int $start
     * @param string|null $file The included file whose text `$source` is.
     * @param \MarkupCarve\Carve\Diagnostics\ByteRange|null $used The definition in that file the reference resolved to: a
     *   file included twice may define the key for each include.
     */
    public function locate(
        string $source,
        ?string $key,
        array $slots,
        int $start,
        int $end,
        ?string $file = null,
        ?ByteRange $used = null,
    ): ?ByteRange {
        $definition = $file === null ? $this->definition($key) : $used;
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
        $place = $definition->startOffset . ':' . $file;
        if (!array_key_exists($place, $this->destinations)) {
            $this->destinations[$place] = $this->destination($source, $definition);
        }

        return $this->destinations[$place];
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
