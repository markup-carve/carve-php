<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Json\DeepJson;

/**
 * The node counts and destinations of an imported tree for `GfmAssessmentFinish`.
 * Writer loss paths are looked up in the encoded tree because diagnostics use JSON pointers.
 *
 * @internal
 */
final class GfmCensus
{
    /**
     * @var array<string, int>
     */
    private array $counts = [];

    /**
     * @var array<string, int>|null
     */
    private ?array $destinations = null;

    /**
     * @var array<mixed>|null
     */
    private ?array $tree = null;

    public function __construct(private Document $document, private string $json)
    {
    }

    public function count(string $type): int
    {
        $this->scan();

        return $this->counts[$type] ?? 0;
    }

    public function destinations(string $key): int
    {
        $this->scan();

        return $this->destinations[$key] ?? 0;
    }

    private function scan(): void
    {
        if ($this->destinations !== null) {
            return;
        }
        $this->destinations = [];
        foreach ((new NodeWalker($this->document))->all() as $node) {
            $type = $node->type()->value;
            $this->counts[$type] = ($this->counts[$type] ?? 0) + 1;
            $url = match (true) {
                $node instanceof Link, $node instanceof Autolink => $node->href,
                $node instanceof Image => $node->src,
                $node instanceof FootnoteRef => $node->key,
                default => null,
            };
            if ($url !== null) {
                $key = ($node instanceof Autolink ? 'link' : $type) . "\0" . $url;
                $this->destinations[$key] = ($this->destinations[$key] ?? 0) + 1;
            }
        }
    }

    /**
     * The node types writer losses name, and whether one names no node.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param array<string, true> $codes
     *
     * @return array{array<string, true>, bool}
     */
    public function writerLossNodes(array $diagnostics, array $codes): array
    {
        $nodes = [];
        $unknown = false;
        foreach ($diagnostics as $diagnostic) {
            if (!isset($codes[$diagnostic->code->value])) {
                continue;
            }
            $type = $diagnostic->path === null ? null : $this->typeAt($diagnostic->path);
            if ($type === null) {
                $unknown = true;
            } else {
                $nodes[$type] = true;
            }
        }

        return [$nodes, $unknown];
    }

    /**
     * @return array<mixed>
     */
    private function tree(): array
    {
        if ($this->tree === null) {
            $tree = DeepJson::decode($this->json, true);
            $this->tree = is_array($tree) ? $tree : [];
        }

        return $this->tree;
    }

    private function typeAt(string $path): ?string
    {
        $value = $this->tree();
        $type = null;
        foreach (array_slice(explode('/', $path), 1) as $segment) {
            if (!is_array($value)) {
                break;
            }
            if (is_string($value['type'] ?? null)) {
                $type = $value['type'];
            }
            $value = $value[str_replace(['~1', '~0'], ['/', '~'], $segment)] ?? null;
        }
        if (is_array($value) && is_string($value['type'] ?? null)) {
            $type = $value['type'];
        }

        return $type === 'document' ? null : $type;
    }
}
