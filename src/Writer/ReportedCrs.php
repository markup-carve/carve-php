<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-W-016: the texts of a tree with a report for the CR that ends them.
 *
 * @internal
 */
final class ReportedCrs
{
    /**
     * @var string
     */
    private const VALUE = '/value';

    /**
     * @var array<string, true> The paths of the texts with a report, and of the nodes around them.
     */
    private array $around = [];

    /**
     * @var array<string, true> The paths of the reports.
     */
    private array $reports = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    public function __construct(private readonly NodeRead $read, private readonly Document $tree, array $diagnostics)
    {
        foreach ($diagnostics as $entry) {
            $path = (string)$entry->path;
            if ($entry->code->value !== 'field-unspellable' || !str_ends_with($path, self::VALUE)) {
                continue;
            }
            for ($at = substr($path, 0, -strlen(self::VALUE)); !isset($this->around[$at]); $at = substr($at, 0, (int)strrpos($at, '/'))) {
                $this->around[$at] = true;
            }
        }
    }

    public function has(string $path): bool
    {
        return isset($this->reports[$path]);
    }

    /**
     * The tree without those CRs and the blanks before them, as its source reads back.
     */
    public function cut(): Document
    {
        $tree = $this->without($this->tree, '');

        return $tree instanceof Document ? $tree : $this->tree;
    }

    private function without(Node $node, string $path): Node
    {
        if ($node instanceof Text) {
            if (!str_ends_with($node->value, "\r")) {
                return $node;
            }
            $this->reports[$path . self::VALUE] = true;

            return $this->read->withValue($node, rtrim(substr($node->value, 0, -1), " \t"));
        }
        $children = $this->read->childList($node);
        $changed = false;
        foreach ($children as $at => $child) {
            $below = $path . '/children/' . $at;
            if (isset($this->around[$below])) {
                $children[$at] = $this->without($child, $below);
                $changed = $changed || $children[$at] !== $child;
            }
        }

        return $changed ? $this->read->withChildren($node, $children) : $node;
    }
}
