<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Layout\Layout;

/**
 * A paragraph whose soft-break lines settle independently keeps the verified join of their Stage B forms.
 *
 * @internal
 */
trait WriteSoftBreakLines
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     */
    private function checkedSoftBreakLines(Node $tree, ?Layout $layout, array $options, ?string $parsed): ?WriteResult
    {
        if ($parsed === null || !str_contains($parsed, '\\{') || !str_contains($parsed, "\n") || str_ends_with($parsed, "\n\n")) {
            return null;
        }
        $children = $this->nodeRead->childList($tree);
        if (
            count($children) !== 1 || !$this->nodeRead->is($children[0], NodeType::Paragraph)
            || Text::treePairOpeners($tree, []) !== []
        ) {
            return null;
        }
        $lines = explode("\n", rtrim($parsed, "\n"));
        if (count($lines) < 2 || in_array('', $lines, true)) {
            return null;
        }
        $forms = [];
        $joined = [];
        foreach ($lines as $line) {
            // Only independent text and complete escaped attribute-looking spans qualify. Pair markers on
            // different lines can change Stage B's canonical escape placement even when the join reads back.
            if (preg_match('~^[\pL\pN ]+(?:\\\\\{[^{}\\\\\r\n]*\})?$~u', $line) !== 1) {
                return null;
            }
            if (!isset($forms[$line])) {
                $written = $this->formatWithDiagnostics($line, $options);
                if ($written->diagnostics !== [] || !str_ends_with($written->source, "\n")) {
                    return null;
                }
                $forms[$line] = substr($written->source, 0, -1);
                if (preg_match('~^[\pL\pN]~u', $forms[$line]) !== 1) {
                    return null;
                }
            }
            $joined[] = $forms[$line];
        }
        $candidate = implode("\n", $joined) . "\n";
        if ($candidate !== $parsed && !$this->readsBack($candidate, $this->trimmedPrint($tree, $layout, $options), $options)) {
            return null;
        }

        return new WriteResult($candidate, []);
    }
}
