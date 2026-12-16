<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

/**
 * @internal
 */
final class DocumentBlocks
{
    /**
     * @var array<string>
     */
    private const DEFINITIONS = [
        'footnote', 'link_reference_definition', 'abbreviation_def', 'snippet_definition', 'citation_definition', 'frontmatter',
    ];

    /**
     * @var array<array{array<string, mixed>, int|null}>
     */
    private array $pending = [];

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $children = [];

    /**
     * @var array<int|null>
     */
    private array $origins = [];

    /**
     * @var array{array<string, mixed>, int|null}|null
     */
    private ?array $leading = null;

    public function count(): int
    {
        return count($this->pending);
    }

    /**
     * @param array<string, mixed> $node
     * @param mixed $index
     */
    public function nested(array $node, mixed $index): bool
    {
        if (isset($node['$host']) || isset($node['$wrapper']) || !in_array($node['type'] ?? null, self::DEFINITIONS, true)) {
            return false;
        }
        $index = $node['$origin'] ?? $index;
        $this->pending[] = [$node, is_int($index) ? $index : null];

        return true;
    }

    /**
     * @param int $from
     * @param array<int, array<string, mixed>> $children
     */
    public function appendDefinitions(int $from, array &$children): void
    {
        $end = count($this->pending);
        for ($i = $from; $i < $end; $i++) {
            [$definition, $origin] = $this->pending[$i];
            $definition['$origin'] = $origin;
            $children[] = $definition;
        }
        while ($end-- > $from) {
            array_pop($this->pending);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $run
     * @param mixed $index
     */
    public function add(array $run, mixed $index): void
    {
        foreach ($run as $node) {
            $this->children[] = $node;
            $origin = $node['$origin'] ?? $index;
            $this->origins[] = is_int($origin) ? $origin : null;
        }
        foreach ($this->pending as [$node, $origin]) {
            if (
                ($node['type'] ?? null) === 'frontmatter' && !$this->leading && ($this->children[0]['type'] ?? null) !== 'frontmatter'
                && ($origin ?? 0) <= 0
            ) {
                $this->leading = [$node, $origin];

                continue;
            }
            $this->children[] = $node;
            $this->origins[] = $origin;
        }
        $this->pending = [];
    }

    /**
     * @return array{array<int, array<string, mixed>>, array<int|null>}
     */
    public function finish(): array
    {
        if ($this->leading !== null) {
            array_unshift($this->children, $this->leading[0]);
            array_unshift($this->origins, $this->leading[1]);
        }
        $children = $this->children;
        $this->children = [];

        return [EditorComments::free($children), $this->origins];
    }
}
