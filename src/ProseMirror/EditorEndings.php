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
     * @param array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry> $hosts
     * @param array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry> $marks
     * @param bool $loading
     */
    public function __construct(
        private readonly array $hosts,
        private readonly array $marks,
        private readonly bool $loading = false,
    ) {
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
    public function visit(array $node): array
    {
        $meta = Kit::carveOf($node);
        $host = $this->hosts[Kit::str($node['type'] ?? null)] ?? null;
        $literal = ($meta['$literalCr'] ?? null) === true;
        $normalized = $literal || $host !== null ? $node : $this->attributes($node);
        $found = $normalized !== $node;
        if (!$this->loading) {
            $node = $normalized;
        }
        $content = Kit::nodes($node['content'] ?? null);
        $prose = ($node['type'] ?? null) === NodeType::Paragraph->value && !isset($meta['$type']);
        [$updatedContent, $textFound] = $this->children($content, $literal, $prose);
        if ($updatedContent !== $content) {
            $node['content'] = $updatedContent;
        }
        if ($this->loading && ($found || $textFound) && ($host === null || $host->carve)) {
            $meta['$literalCr'] = true;
            $attrs = Kit::map($node['attrs'] ?? null);
            $attrs['carve'] = $meta;
            $node['attrs'] = $attrs;
        }

        return $node;
    }

    /**
     * @param array<int, EditorNode> $content
     * @param bool $literal
     * @param bool $prose
     *
     * @return array{array<int, EditorNode>, bool}
     */
    private function children(array $content, bool $literal, bool $prose): array
    {
        $found = false;
        $updatedContent = $content;
        foreach ($content as $at => $child) {
            if (($child['type'] ?? null) === NodeType::Text->value) {
                if ($literal && (!$prose || in_array('code', array_column(Kit::nodes($child['marks'] ?? null), 'type'), true))) {
                    continue;
                }
                $updated = $this->text($child, $content[$at + 1] ?? []);
                if ($this->loading) {
                    $found = $found || $updated !== $child;

                    continue;
                }
            } else {
                $updated = $this->visit($child);
            }
            if ($updated !== $child) {
                $updatedContent[$at] = $updated;
            }
        }

        return [$updatedContent, $found];
    }

    /**
     * @phpstan-param EditorNode $node
     * @phpstan-param EditorNode $next
     *
     * @phpstan-return EditorNode
     *
     * @param array<string, array|bool|float|int|string|null|object> $node
     * @param array<string, array|bool|float|int|string|null|object> $next
     *
     * @return array<string, array|bool|float|int|string|null|object>
     */
    private function text(array $node, array $next): array
    {
        $text = Kit::str($node['text'] ?? null);
        if (!str_contains($text, "\r")) {
            return $node;
        }
        if ($this->splitPair($node, $next)) {
            $text = substr($text, 0, -1);
        }
        $node['text'] = str_replace("\r\n", "\n", $text);
        if ($text === '') {
            $this->validateMarks(Kit::nodes($node['marks'] ?? null));
        }

        return $node;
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
                $attrs[$name] = str_replace("\r\n", "\n", $value);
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
