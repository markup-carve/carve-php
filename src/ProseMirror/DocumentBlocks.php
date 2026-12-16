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
     * @var array<array{array<string, mixed>, int|null, int}>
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
        $this->pending[] = [$node, is_int($index) ? $index : null, 0];

        return true;
    }

    public function place(int $from, int $at): void
    {
        $end = count($this->pending);
        for ($i = $from; $i < $end; $i++) {
            $this->pending[$i][2] = $at;
        }
    }

    /**
     * Only an expanded include can hold document definitions among its typed children.
     *
     * @param int $from
     * @param array<int, array<string, mixed>> $children
     *
     * @return array<int, array<string, mixed>>
     */
    public function keep(int $from, array $children): array
    {
        $out = [];
        $at = 0;
        $end = count($this->pending);
        for ($i = $from; $i < $end; $i++) {
            [$definition, , $before] = $this->pending[$i];
            while ($at < $before && isset($children[$at])) {
                $out[] = $children[$at++];
            }
            $out[] = $definition;
        }
        while ($end-- > $from) {
            array_pop($this->pending);
        }

        return array_merge($out, array_slice($children, $at));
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
