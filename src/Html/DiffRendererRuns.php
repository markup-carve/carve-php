<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Engine;

/**
 * The top-level blocks of the array-backed render diff as the render writes them: a run of definitions has one
 * template (C2-H-178, C2-H-216).
 *
 * @phpstan-import-type DiffNode from \MarkupCarve\Carve\Html\DiffRenderer
 * @phpstan-import-type Step from \MarkupCarve\Carve\Html\DiffRenderer
 *
 * @internal
 */
trait DiffRendererRuns
{
    /**
     * What the steps of the definitions of the after tree write, by position: the first of a run its template, the others
     * nothing.
     *
     * @param list<Step> $steps
     *
     * @return array<int, string>
     */
    private function runTemplates(array $steps): array
    {
        if (!$this->engineOptions->roundtrip) {
            return [];
        }
        $html = [];
        $runs = [];
        $kind = null;
        $first = 0;
        $start = null;
        foreach ($steps as $at => $step) {
            if (!isset($step['next'])) {
                continue;
            }
            $start ??= $at;
            $type = NodeType::tryFrom($step['next']['type']);
            if (!in_array($type, [NodeType::AbbreviationDef, NodeType::SnippetDefinition, NodeType::Frontmatter], true)) {
                $kind = null;

                continue;
            }
            if ($type !== $kind || $type === NodeType::Frontmatter) {
                $first = $at;
            }
            $kind = $type;
            unset($step['next'][DiffDefinitions::FIELD]);
            $runs[$first][] = $step['next'];
            $html[$at] = '';
        }
        foreach ($runs as $at => $run) {
            $html[$at] = $this->runHtml($run, $at === $start);
        }

        return $html;
    }

    /**
     * @param list<DiffNode> $run
     * @param bool $first The run holds the first block of the tree.
     */
    private function runHtml(array $run, bool $first): string
    {
        $doc = $this->next;
        $this->nextTargets->startsTree = $first && $run[0] === ($doc['children'][0] ?? null);
        $doc['children'] = $run;
        try {
            return Engine::render($doc, $this->options, fragment: $this->nextTargets);
        } finally {
            $this->nextTargets->startsTree = true;
        }
    }
}
