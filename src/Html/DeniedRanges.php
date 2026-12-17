<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeMemo;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Node;

/**
 * C2-W-138: source spans for both renderers, independent of the path of the use.
 *
 * @internal
 */
final class DeniedRanges
{
    /**
     * @var array<string, \MarkupCarve\Carve\Diagnostics\ByteRange>
     */
    private array $definitions = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Diagnostics\ByteRange|null>
     */
    private array $destinations = [];

    public function __construct(private readonly Document|Node $doc)
    {
    }

    private function indexDefinitions(): void
    {
        foreach ($this->doc->children ?? [] as $child) {
            if ($child instanceof LinkReferenceDefinition && $child->pos !== null && $child->pos->file === null) {
                $this->definitions[$child->key] ??= new ByteRange($child->pos->startOffset, $child->pos->endOffset);
            }
            if (
                $child instanceof Node && $child->kind === NodeType::LinkReferenceDefinition
                && $child->file === null && $child->start >= 0
            ) {
                $key = $child->f['key'] ?? null;
                if (is_string($key)) {
                    $this->definitions[$key] ??= new ByteRange($child->start, $child->end);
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
     */
    public function locate(string $source, ?string $key, array $slots, int $start, int $end): ?ByteRange
    {
        if ($key !== null && $this->definitions === []) {
            $this->indexDefinitions();
        }
        $definition = $key === null ? null : $this->definitions[$key] ?? null;
        if (isset($slots['attribute'])) {
            $range = $this->attribute($source, $slots, $start, $end);
            if ($range !== null || $definition === null) {
                return $range;
            }

            return $this->attribute($source, $slots, $definition->startOffset, $definition->endOffset);
        }
        if ($definition === null) {
            return null;
        }
        if (!array_key_exists($key, $this->destinations)) {
            $this->destinations[$key] = $this->destination($source, $definition);
        }

        return $this->destinations[$key];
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
        $memo = new AttributeMemo();
        $open = strpos($text, '{');
        while ($open !== false) {
            $after = AttributeParser::read($text, $open, strlen($text), new Attrs(), true, $memo);
            if ($after < 0) {
                $open = strpos($text, '{', $open + 1);

                continue;
            }
            $at = $this->valueStart($text, $open, $after, (string)$slots['attribute'], (string)$slots['value']);
            if ($at !== null) {
                $range = new ByteRange(
                    $start + $this->rawOffset($text, $at, (int)$slots['offset']),
                    $start + $this->rawOffset($text, $at, (int)$slots['end']),
                );
            }
            $open = strpos($text, '{', $after);
        }

        return $range;
    }

    private function valueStart(string $text, int $open, int $end, string $name, string $value): ?int
    {
        $found = null;
        $at = $open + 1;
        while ($at < $end - 1) {
            $at += strspn($text, ' ', $at);
            $equals = $at + strcspn($text, ' =}', $at);
            if ($text[$equals] !== '=') {
                $at = $equals + 1;

                continue;
            }
            $key = strtolower(substr($text, $at, $equals - $at));
            $at = $equals + 1;
            $quoted = $text[$at] === '"' || $text[$at] === "'";
            $from = $quoted ? $at + 1 : $at;
            $decoded = '';
            if ($quoted) {
                $at = AttributeParser::quoted($text, $at, $end, $decoded);
            } else {
                $at += strcspn($text, Tables::ATTR_UNQUOTED_VALUE_EXCLUDED, $at);
                $decoded = substr($text, $from, $at - $from);
            }
            if ($key === $name && $decoded === $value) {
                $found = $from;
            }
        }

        return $found;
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
