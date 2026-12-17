<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

/**
 * C2-B-010 applies before marks and soft breaks separate adjacent text.
 *
 * @phpstan-import-type EditorNodes from \MarkupCarve\Carve\ProseMirror\Kit
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 *
 * @internal
 */
final class EditorEndings
{
    /**
     * @param array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry> $hosts
     */
    public function __construct(private readonly array $hosts)
    {
    }

    /**
     * @param array<int, EditorNode> $content
     *
     * @return EditorNodes
     */
    public function normalize(array $content): array
    {
        foreach ($content as $at => $node) {
            $text = $node['text'] ?? null;
            if (is_string($text) && str_contains($text, "\r")) {
                $next = $content[$at + 1] ?? [];
                if (
                    ($node['type'] ?? null) === 'text' && ($next['type'] ?? null) === 'text'
                    && str_ends_with($text, "\r") && str_starts_with(Kit::str($next['text'] ?? null), "\n")
                ) {
                    $text = substr($text, 0, -1);
                }
                $node['text'] = str_replace("\r\n", "\n", $text);
            }
            if (!isset($this->hosts[Kit::str($node['type'] ?? null)])) {
                $node = $this->attributes($node);
            }
            if (is_array($node['content'] ?? null)) {
                $node['content'] = $this->normalize(Kit::nodes($node['content']));
            }
            $content[$at] = $node;
        }

        return $content;
    }

    /**
     * @phpstan-param EditorNode $node
     *
     * @param array<string, array|bool|float|int|string|null|object> $node
     *
     * @return EditorNode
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
}
