<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 *
 * @internal
 */
final class InlineNames
{
    /**
     * @var list<string>
     */
    private const NAMED = [NodeType::Tag->value, NodeType::Mention->value, NodeType::Symbol->value];

    public function __construct(private EditorQuotes $quotes)
    {
    }

    /**
     * @param array<int, EditorNode> $nodes
     * @param string $closer
     *
     * @return array<int, EditorNode>
     */
    public function separate(array $nodes, string $closer): array
    {
        $out = [];
        $last = '';
        foreach ($nodes as $at => $node) {
            $type = $node['type'] ?? null;
            if ($type === NodeType::Comment->value && ($node['form'] ?? null) === 'braced') {
                $out[] = $node;

                continue;
            }
            $separator = false;
            if (!isset($node['$host']) && in_array($type, self::NAMED, true)) {
                $source = $this->source($node);
                if (preg_match('/[\p{L}\p{N}]$/uD', $last) && $source !== null && !isset($node['attrs'])) {
                    $node['type'] = 'text';
                    $node['value'] = $source;
                    unset($node['name'], $node['kind'], $node['target'], $node['label']);
                } else {
                    $separator = $type !== NodeType::Symbol->value && $this->runsOn($this->word($node), $nodes, $at, $closer);
                }
            }
            $last = $this->word($node);
            $out[] = $node;
            if ($separator) {
                $out[] = InlineEdits::SEPARATOR;
            }
        }

        return $out;
    }

    /**
     * @phpstan-param EditorNode $node
     *
     * @param array<string, array|bool|float|int|string|null|object> $node
     */
    private function word(array $node): string
    {
        return Kit::str(match ($node['type'] ?? null) {
            NodeType::Text->value => $node['value'] ?? null,
            NodeType::Abbreviation->value => $node['key'] ?? null,
            NodeType::Tag->value => $node['name'] ?? null,
            NodeType::Mention->value => $node['target'] ?? null,
            default => '',
        });
    }

    /**
     * @phpstan-param EditorNode $node
     *
     * @param array<string, array|bool|float|int|string|null|object> $node
     */
    private function source(array $node): ?string
    {
        $name = Kit::str($node['name'] ?? null);

        return match ($node['type'] ?? null) {
            NodeType::Tag->value => '#' . $name,
            NodeType::Symbol->value => ':' . $name . ':',
            default => ($node['kind'] ?? null) === 'user' ? '@' . $this->word($node) : null,
        };
    }

    /**
     * @param string $part
     * @param array<int, EditorNode> $nodes
     * @param int $at
     * @param string $closer
     */
    private function bare(string $part, array $nodes, int $at, string $closer): bool
    {
        if ($closer === '' || !preg_match('/^[.-]+$/D', $part) || str_contains($part, '--') || str_contains($part, '..')) {
            return false;
        }
        while (isset($nodes[$at]) && preg_match('/^[.-]+$/D', $this->quotes->source($nodes[$at]))) {
            $at++;
        }

        return !isset($nodes[$at]);
    }

    /**
     * @param string $name
     * @param array<int, EditorNode> $nodes
     * @param int $at
     * @param string $closer
     */
    private function runsOn(string $name, array $nodes, int $at, string $closer): bool
    {
        $next = $nodes[$at + 1] ?? null;
        $tail = $this->quotes->source($next ?? []);
        $typed = $next !== null && ($next['type'] ?? null) !== NodeType::SmartPunctuation->value;
        if ($typed && !$this->bare($tail, $nodes, $at + 2, $closer)) {
            return preg_match('/^[\p{L}\p{N}\p{M}]/u', $tail) === 1;
        }
        $part = $tail;
        $end = $at + 2;
        while (isset($nodes[$end]) && preg_match('/^[\w.-]*$/D', $part)) {
            $part = $this->quotes->source($nodes[$end]);
            if ($part === '') {
                break;
            }
            $tail .= $part;
            $end++;
        }
        $source = $name . $tail . (isset($nodes[$end]) ? '' : $closer);
        preg_match('/^[\w.-]*/', $source, $match);
        $run = $match[0] ?? '';
        if (preg_match('/^[\p{L}\p{N}\p{M}]/u', substr($source, strlen($run)))) {
            return true;
        }
        preg_match('/^[\w-]+(?:\.[\w-]+)*/', $run, $match);

        return rtrim($match[0] ?? '', '.-') !== $name;
    }
}
