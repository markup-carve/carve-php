<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * The node counts and destinations of an imported tree for `GfmAssessmentFinish`. Counts are read off the encoded tree;
 * the tree is decoded only when a destination or a writer loss path has to be read.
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

    public function __construct(private string $json)
    {
    }

    public function count(string $type): int
    {
        return $this->counts[$type] ??= substr_count($this->json, '"type":"' . $type . '"');
    }

    public function destinations(string $key): int
    {
        if ($this->destinations === null) {
            $this->destinations = [];
            $pending = [$this->tree()];
            while ($pending !== []) {
                $node = array_pop($pending);
                $this->record($node);
                foreach ($node as $value) {
                    if (is_array($value)) {
                        $pending[] = $value;
                    }
                }
            }
        }

        return $this->destinations[$key] ?? 0;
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
            if (!isset($codes[$diagnostic->code])) {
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
            $tree = json_decode($this->json, true, 100000);
            $this->tree = is_array($tree) ? $tree : [];
        }

        return $this->tree;
    }

    /**
     * @param array<mixed> $node
     */
    private function record(array $node): void
    {
        $type = $node['type'] ?? null;
        $url = match ($type) {
            'link', 'autolink' => $node['href'] ?? null,
            'image' => $node['src'] ?? null,
            'footnote_ref' => $node['key'] ?? null,
            default => null,
        };
        if (is_string($type) && is_string($url)) {
            $key = ($type === 'autolink' ? 'link' : $type) . "\0" . $url;
            $this->destinations[$key] = ($this->destinations[$key] ?? 0) + 1;
        }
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
