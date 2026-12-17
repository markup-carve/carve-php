<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\CarveOptionError;

/**
 * C2-B-010 applies before marks and soft breaks separate adjacent text.
 *
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 *
 * @internal
 */
final class EditorEndings
{
    /**
     * @var array<string, true>|null
     */
    private ?array $literal;

    /**
     * @var array<string, true>
     */
    private array $found = [];

    /**
     * @param array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry> $hosts
     * @param array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry> $marks
     * @param array<string>|null $preserved
     */
    public function __construct(
        private readonly array $hosts,
        private readonly array $marks = [],
        ?array $preserved = null,
    ) {
        $this->literal = $preserved === null ? null : array_fill_keys($preserved, true);
    }

    /**
     * @return array<string>
     */
    public function originals(): array
    {
        return array_map(strval(...), array_keys($this->found));
    }

    private function ending(string $value): string
    {
        if (isset($this->literal[$value])) {
            return $value;
        }

        if ($this->literal === null && str_contains($value, "\r\n")) {
            $this->found[$value] = true;
        }

        return str_replace("\r\n", "\n", $value);
    }

    /**
     * @param array<int, EditorNode> $content
     *
     * @return array<int, EditorNode>
     */
    public function normalize(array $content): array
    {
        foreach ($content as $at => $node) {
            $text = $node['text'] ?? null;
            if (is_string($text) && str_contains($text, "\r")) {
                $next = $content[$at + 1] ?? [];
                if ($this->splitPair($node, $next)) {
                    $text = substr($text, 0, -1);
                }
                $node['text'] = $this->ending($text);
                if ($text === '') {
                    $this->validateMarks(Kit::nodes($node['marks'] ?? null));
                }
            }
            if (!isset($this->hosts[Kit::str($node['type'] ?? null)])) {
                $node = $this->attributes($node);
            }
            if (is_array($node['content'] ?? null)) {
                $children = Kit::nodes($node['content']);
                $normalized = $this->normalize($children);
                if ($normalized !== $children) {
                    $node['content'] = $normalized;
                }
            }
            if ($node !== $content[$at]) {
                $content[$at] = $node;
            }
        }

        return $content;
    }

    /**
     * @phpstan-param EditorNode $node
     *
     * @phpstan-return EditorNode
     *
     * @param array<string, array|bool|float|int|string|null|object> $node
     *
     * @return array<string, array|bool|float|int|string|null|object>
     */
    private function attributes(array $node): array
    {
        $attrs = Kit::map($node['attrs'] ?? null);
        foreach ($attrs as $name => $value) {
            if (is_string($value) && $name !== 'src' && $name !== 'href' && str_contains($value, "\r\n")) {
                $attrs[$name] = $this->ending($value);
                $node['attrs'] = $attrs;
            }
        }

        return $node;
    }

    /**
     * @param array<int, EditorNode> $marks
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private function validateMarks(array $marks): void
    {
        $known = Kit::inverse(Kit::MARKS) + $this->marks + ['code' => true, 'carveTextData' => true];
        foreach ($marks as $mark) {
            $type = Kit::str($mark['type'] ?? null);
            if (!isset($known[$type])) {
                throw new CarveOptionError('doc', sprintf('ProseMirrorToCarve: no Carve node for the ProseMirror mark "%s"', $type));
            }
        }
    }

    /**
     * @phpstan-param EditorNode $node
     * @phpstan-param EditorNode $next
     *
     * @param array<string, array|bool|float|int|string|null|object> $node
     * @param array<string, array|bool|float|int|string|null|object> $next
     */
    private function splitPair(array $node, array $next): bool
    {
        return ($node['type'] ?? null) === NodeType::Text->value && ($next['type'] ?? null) === NodeType::Text->value
            && str_ends_with(Kit::str($node['text'] ?? null), "\r") && str_starts_with(Kit::str($next['text'] ?? null), "\n");
    }
}
