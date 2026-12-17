<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Import\Destinations;

/**
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 *
 * @internal
 */
final class InlineEdits
{
    /**
     * @var array<string, string>
     */
    public const SEPARATOR = ['type' => 'comment', 'form' => 'braced', 'value' => ''];

    private EditorQuotes $quotes;

    private InlineNames $names;

    public function __construct(private EditorLines $lines, private EditorComments $comments)
    {
        $this->quotes = new EditorQuotes();
        $this->names = new InlineNames($this->quotes);
    }

    /**
     * C2-I-067: a destination holds no whitespace, so it is spelled as an import spells it (C2-M-050). A lone CR is no
     * line ending (C2-B-010): a parsed destination can hold one and keeps it. A heading reference keeps the address it
     * resolved to, as a heading id can hold a space.
     */
    public function destination(string $url, bool $isHeadingReference): string
    {
        return $isHeadingReference || strpbrk($url, " \t\n") === false ? $url : Destinations::spelled($url);
    }

    /**
     * @param array<int, EditorNode> $nodes
     * @param string $type
     * @param bool $caption
     */
    public function loose(array $nodes, string $type, bool $caption): bool
    {
        if ($type === NodeType::Line->value && count($this->lines->split([['type' => 'line', 'children' => $nodes]])) > 1) {
            return true;
        }

        return $this->tidy($nodes, $type, false, $caption) !== $nodes;
    }

    /**
     * @param array<int, EditorNode> $nodes
     * @param string $type
     * @param bool $spaces
     * @param bool $caption
     *
     * @return array<int, EditorNode>
     */
    public function tidy(array $nodes, string $type, bool $spaces = false, bool $caption = false): array
    {
        if (!$spaces && $type === NodeType::CellParagraph->value) {
            $this->trimEnd($nodes);
        }
        // Before the comments: a space that goes anyway is no reason to brace one.
        if (!$spaces && $type !== NodeType::Line->value) {
            $nodes = $this->edges($nodes);
        }
        $nodes = $this->separate($nodes);
        if (
            $type === NodeType::Paragraph->value && !$caption && isset($nodes[0])
            && $this->comments->line($nodes[0]) && !isset($nodes[0]['$host'])
        ) {
            $this->comments->brace($nodes[0]);
        }

        return $nodes;
    }

    /**
     * @param array<int, EditorNode> $nodes
     *
     * @return array<int, EditorNode>
     */
    public function title(array $nodes): array
    {
        $this->trimEnd($nodes);

        return $this->separate($nodes);
    }

    /**
     * @param array<int, EditorNode> $nodes
     *
     * @return array<int, EditorNode>
     */
    private function separate(array $nodes): array
    {
        $last = count($nodes) - 1;
        if ($last > 0 && $this->comments->line($nodes[$last - 1]) && $this->blank($nodes[$last])) {
            array_pop($nodes);
        }
        $nodes = $this->siblings($nodes, '');
        $previous = null;
        $this->abbreviations($nodes, $previous);
        $this->quotes->turn($nodes);

        return $nodes;
    }

    /**
     * @param array<int, EditorNode> $nodes
     * @param string $parent
     *
     * @return array<int, EditorNode>
     */
    private function siblings(array $nodes, string $parent): array
    {
        $out = [];
        foreach ($nodes as $at => $node) {
            if (isset($node['$host'])) {
                $out[] = $node;

                continue;
            }
            if (is_array($node['children'] ?? null)) {
                $node['children'] = $this->siblings(Kit::nodes($node['children']), Kit::str($node['type'] ?? null));
            }
            $next = $nodes[$at + 1] ?? null;
            if ($this->comments->line($node)) {
                if ($next === null ? $parent !== '' : ($next['type'] ?? null) !== NodeType::SoftBreak->value) {
                    $this->comments->brace($node);
                } else {
                    $this->beforeComment($out, $node);
                }
            }
            $this->append($out, $node);
        }

        return $this->names->separate($out, $parent === NodeType::Underline->value ? '_' : '');
    }

    /**
     * @phpstan-param EditorNode $node
     *
     * @param array<int, EditorNode> $out
     * @param array<string, array|bool|float|int|string|null|object> $node
     */
    private function append(array &$out, array $node): void
    {
        $at = count($out) - 1;
        $before = $out[$at]['type'] ?? null;
        $type = $node['type'] ?? null;
        if (Kit::map($out[$at]['attrs'] ?? null) !== [] || isset($out[$at]['$host'])) {
            $out[] = $node;

            return;
        }
        $literal = $before === NodeType::Math->value || $before === NodeType::LiteralInline->value;
        if ($type === NodeType::RawInline->value && ($literal || $before === NodeType::Code->value)) {
            $out[] = self::SEPARATOR;
        }
        if ($type === NodeType::Code->value && $before === NodeType::Code->value) {
            if (!$this->plain($out[$at]) && !$this->plain($node)) {
                $out[] = self::SEPARATOR;
                $out[] = $node;

                return;
            }
            if (is_string($out[$at]['value'] ?? null)) {
                $out[$at]['value'] .= Kit::str($node['value'] ?? null);
            }
            $out[$at] += $node;

            return;
        }
        if ($type === NodeType::Code->value && $literal) {
            $value = Kit::str($node['value'] ?? null);
            $spaces = strspn($value, ' ');
            if ($spaces > 0 && $spaces < strlen($value)) {
                $out[] = ['type' => 'text', 'value' => substr($value, 0, $spaces)];
                $node['value'] = substr($value, $spaces);
            } else {
                $out[] = self::SEPARATOR;
            }
        }
        $out[] = $node;
    }

    /**
     * @phpstan-param EditorNode $node
     *
     * @param array<string, array|bool|float|int|string|null|object> $node
     */
    public function plain(array $node): bool
    {
        return count($node) === (isset($node['$pointer']) ? 3 : 2) && is_string($node['value'] ?? null);
    }

    /**
     * @phpstan-param EditorNode $node
     *
     * @param array<string, array|bool|float|int|string|null|object> $node
     */
    private function blank(array $node): bool
    {
        return ($node['type'] ?? null) === NodeType::Text->value && !isset($node['$host']) && $this->plain($node)
            && trim(Kit::str($node['value'] ?? null), " \t") === '';
    }

    private function endsWord(string $word): bool
    {
        return preg_match('/[\p{L}\p{N}]$/uD', $word) === 1;
    }

    /**
     * @phpstan-param EditorNode $node
     *
     * @param array<string, array|bool|float|int|string|null|object> $node
     */
    private function continues(array $node): bool
    {
        return match ($node['type'] ?? null) {
            NodeType::Text->value, NodeType::Abbreviation->value => preg_match('/^[\p{L}\p{N}]/u', $this->quotes->source($node)) === 1,
            default => false,
        };
    }

    /**
     * @param array<array-key, mixed> $node
     */
    public function asText(array &$node): void
    {
        $node['type'] = 'text';
        $node['value'] = $node['key'] ?? '';
        unset($node['key'], $node['namespace'], $node['expansion']);
    }

    private function mark(string $type): bool
    {
        return $type !== NodeType::InlineFootnote->value && isset(Kit::MARKS[$type]);
    }

    /**
     * @param array<int, EditorNode> $nodes
     * @param array{node: array<array-key, mixed>}|null $previous
     */
    private function abbreviations(array &$nodes, ?array &$previous): void
    {
        foreach ($nodes as &$node) {
            $type = Kit::str($node['type'] ?? null);
            if (isset($node['$host'])) {
                $previous = null;
            } elseif ($type === NodeType::Text->value || $type === NodeType::Abbreviation->value) {
                if (($previous['node']['type'] ?? null) === NodeType::Abbreviation->value && $this->continues($node)) {
                    $this->asText($previous['node']);
                }
                if (
                    $type === NodeType::Abbreviation->value
                    && $this->endsWord($this->quotes->source(Kit::map($previous['node'] ?? null)))
                ) {
                    $this->asText($node);
                }
                $previous = ['node' => &$node];
            } elseif ($type !== NodeType::Comment->value) {
                $mark = $this->mark($type) && is_array($node['children'] ?? null);
                if (!$mark) {
                    $previous = null;
                }
                if (is_array($node['children'] ?? null)) {
                    $children = Kit::nodes($node['children']);
                    $this->abbreviations($children, $previous);
                    $node['children'] = $children;
                }
                if (!$mark) {
                    $previous = null;
                }
            }
        }
    }

    /**
     * @phpstan-param EditorNode $comment
     *
     * @param array<int, EditorNode> $nodes
     * @param array<string, array|bool|float|int|string|null|object> $comment
     */
    private function beforeComment(array &$nodes, array &$comment): void
    {
        $at = count($nodes) - 1;
        while ($at >= 0 && $this->blank($nodes[$at])) {
            array_pop($nodes);
            $at--;
        }
        if (($nodes[$at]['type'] ?? null) !== NodeType::Text->value || isset($nodes[$at]['$host'])) {
            return;
        }
        $value = rtrim(Kit::str($nodes[$at]['value'] ?? null), " \t");
        if ($value === '') {
            $this->comments->brace($comment);
        } else {
            $nodes[$at]['value'] = $value;
        }
    }

    /**
     * @param array<int, EditorNode> $nodes
     */
    private function trimEnd(array &$nodes): void
    {
        while ($nodes !== []) {
            $at = count($nodes) - 1;
            if (isset($nodes[$at]['$host'])) {
                return;
            }
            $type = $nodes[$at]['type'] ?? null;
            if ($type === NodeType::Text->value) {
                $nodes[$at]['value'] = rtrim(Kit::str($nodes[$at]['value'] ?? null), " \t");
                if ($nodes[$at]['value'] !== '') {
                    return;
                }
            } elseif ($type !== NodeType::SoftBreak->value) {
                return;
            }
            array_pop($nodes);
        }
    }

    /**
     * @param array<int, EditorNode> $nodes
     * @param bool $nested
     *
     * @return array<int, EditorNode>
     */
    private function edges(array $nodes, bool $nested = false): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $at = count($out) - 1;
            $before = $out[$at]['type'] ?? null;
            $starts = in_array($before, [NodeType::SoftBreak->value, NodeType::HardBreak->value], true) || (!$nested && $at < 0);
            $type = Kit::str($node['type'] ?? null);
            if (isset($node['$host'])) {
                $out[] = $node;

                continue;
            }
            if ($starts && $type === NodeType::SoftBreak->value) {
                continue;
            }
            if ($this->mark($type) && is_array($node['children'] ?? null)) {
                $node['children'] = $this->edges(Kit::nodes($node['children']), true);
            }
            if ($starts && $type === NodeType::Text->value) {
                $node['value'] = ltrim(Kit::str($node['value'] ?? null), " \t");
                if ($node['value'] === '') {
                    continue;
                }
            }
            $out[] = $node;
        }
        if (!$nested) {
            $this->trimBreaks($out);
        }

        return $out;
    }

    /**
     * @param array<int, EditorNode> $nodes
     */
    private function trimBreaks(array &$nodes): void
    {
        $at = count($nodes) - 1;
        while (($nodes[$at]['type'] ?? null) === NodeType::SoftBreak->value && !isset($nodes[$at]['$host'])) {
            array_pop($nodes);
            $at--;
        }
    }
}
