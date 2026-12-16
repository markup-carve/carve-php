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
        if (isset($node['$host']) || !in_array($node['type'] ?? null, self::DEFINITIONS, true)) {
            return false;
        }
        $this->pending[] = [$node, is_int($index) ? $index : null];

        return true;
    }

    /**
     * @param int $from
     *
     * @return array<int, array<string, mixed>>
     */
    public function keep(int $from): array
    {
        $out = [];
        for ($i = count($this->pending) - 1; $i >= $from; $i--) {
            $out[] = $this->pending[$i][0];
            array_pop($this->pending);
        }

        return array_reverse($out);
    }

    /**
     * @param array<int, array<string, mixed>> $run
     * @param mixed $index
     */
    public function add(array $run, mixed $index): void
    {
        foreach ($run as $node) {
            $this->children[] = $node;
            $this->origins[] = is_int($index) ? $index : null;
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
