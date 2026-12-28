<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Paragraph;

/**
 * The definitions of a tree that the texts of a table can meet. A table written on its own needs no others, and a note
 * needs its key alone: a loss in its body would keep the escapes of the cells from being found.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class CellDefinitions
{
    /**
     * The definitions, each with a run of letters and digits that a text which meets it holds. Empty for any text.
     *
     * @var list<array{string, \MarkupCarve\Carve\Ast\Node}>
     */
    private array $definitions = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<\MarkupCarve\Carve\Ast\Node> $definitions
     */
    public function __construct(private readonly NodeRead $read, array $definitions)
    {
        foreach ($definitions as $definition) {
            $key = $this->read->string($definition, 'key') ?? $this->read->name($definition) ?? '';
            $this->definitions[] = [$this->sign($key), $this->withoutBody($definition)];
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node\Table> $tables
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    public function for(array $tables): array
    {
        if ($this->definitions === []) {
            return [];
        }
        $words = [];
        foreach ($tables as $table) {
            $this->read($table, $words);
        }
        $found = [];
        foreach ($this->definitions as [$sign, $definition]) {
            if ($sign === '' || isset($words[$sign])) {
                $found[] = $definition;
            }
        }

        return $found;
    }

    /**
     * The first run of letters and digits in `$key`. Letters outside ASCII fold in more ways than one.
     */
    private function sign(string $key): string
    {
        return preg_match('/^[\x00-\x7F]*$/D', $key) === 1 && preg_match('/[a-z\d]+/i', $key, $run) === 1 ? strtolower($run[0]) : '';
    }

    /**
     * Adds each run of letters and digits in a string below `$value` to `$words`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $value
     * @param array<string, true> $words
     */
    private function read(Node|array $value, array &$words): void
    {
        foreach ($value instanceof Node ? $this->read->fields($value) : $value as $part) {
            if (is_string($part)) {
                preg_match_all('/[a-z\d]+/i', $part, $runs);
                foreach ($runs[0] as $run) {
                    $words[strtolower($run)] = true;
                }
            } elseif ($part instanceof Node || is_array($part)) {
                $this->read($part, $words);
            }
        }
    }

    private function withoutBody(Node $definition): Node
    {
        $body = $this->read->text('x');

        return match (true) {
            $definition instanceof Footnote => $this->read->withChildren($definition, [new Paragraph([$body])]),
            $definition instanceof CitationDefinition => $this->read->withChildren($definition, [$body]),
            default => $definition,
        };
    }
}
