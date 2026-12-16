<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 *
 * @internal
 */
final class DefinitionEntries
{
    /**
     * @var array<int, EditorNode>
     */
    private array $out = [];

    /**
     * @var array<int, EditorNode>
     */
    private array $list = [];

    private bool $named = false;

    private bool $edited = false;

    private ?string $last = null;

    private ?string $after = null;

    /**
     * @param array<string, mixed> $wrapper
     */
    public function __construct(private array $wrapper)
    {
    }

    /**
     * @param string $type
     * @param array<string, mixed>|null $entry
     */
    public function add(string $type, ?array $entry): void
    {
        if ($type === 'carveDefinitionTerm' && $this->after !== $type) {
            $this->named = false;
            if ($this->last === NodeType::DefinitionTerm->value) {
                $this->close();
            }
        }
        if (str_starts_with($type, 'carveDefinition')) {
            $this->after = $type;
        }
        if ($entry === null) {
            $this->edited = true;

            return;
        }
        $kind = Kit::str($entry['type'] ?? null);
        if ($kind === NodeType::DefinitionDescription->value && !$this->named) {
            $this->close();
            foreach (Kit::nodes($entry['children'] ?? null) as $child) {
                $this->out[] = $child;
            }

            return;
        }
        if ($kind !== NodeType::Comment->value) {
            $this->last = $kind;
        }
        $this->named = $this->named || $kind === NodeType::DefinitionTerm->value;
        $this->list[] = $entry;
    }

    /**
     * @return array<int, EditorNode>
     */
    public function finish(): array
    {
        $this->close();

        return $this->out;
    }

    private function close(): void
    {
        $first = 0;
        $end = count($this->list);
        while (($this->list[$first]['type'] ?? null) === NodeType::Comment->value) {
            $this->out[] = $this->list[$first++];
        }
        if ($first < $end) {
            while ($this->edited && ($this->list[$end - 1]['type'] ?? null) === NodeType::Comment->value) {
                $end--;
            }
            $this->out[] = $this->wrapper + ['children' => array_slice($this->list, $first, $end - $first)];
            unset($this->wrapper['attrs'], $this->wrapper['id']);
            foreach (array_slice($this->list, $end) as $comment) {
                $this->out[] = $comment;
            }
        }
        $this->list = [];
        $this->last = null;
        $this->named = false;
    }
}
