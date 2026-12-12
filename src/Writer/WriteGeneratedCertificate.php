<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Layout\Layout;

/**
 * Certifies the first source of an internally built tree before the writer starts its repair rounds.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteGeneratedCertificate
{
    /**
     * A lossless local source whose escape ownership is decided can be checked once, instead of doing the full repair.
     * Supplied trees keep the ordinary procedure.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult|null $early
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<string, array<int, true>> $localEscapes
     * @param bool $undecided
     * @param bool $risk
     */
    private function certifiedGeneratedWrite(
        ?WriteResult $early,
        Node $tree,
        ?Layout $layout,
        array $options,
        WriteResult $result,
        array $localEscapes,
        bool $undecided,
        bool $risk,
    ): ?WriteResult {
        if ($early !== null) {
            return $early;
        }
        if (
            $this->readsSupplied || $risk || $undecided || $result->diagnostics !== []
            || $localEscapes === [] || !$this->hasPlainGeneratedText($tree)
        ) {
            return null;
        }
        // A literal bracket pair or code run can read back even though a later writer round removes a redundant
        // escape. Let that round choose the canonical spelling.
        if (
            str_contains($result->source, '\\]\\[') || str_contains($result->source, '\\][')
            || preg_match('~\\\\`[A-Za-z0-9 ]+\\\\?`~', $result->source) === 1
        ) {
            return null;
        }

        return $this->readsBack($result->source, $this->trimmedPrint($tree, $layout, $options), $options)
            ? $result : null;
    }

    /**
     * Only text with no Carve delimiter, escape, caret, or line feed can use the generated certificate. A text value
     * outside this closed alphabet can influence a later repair round even when the first source reads back.
     */
    private function hasPlainGeneratedText(Node $node): bool
    {
        if ($node instanceof SoftBreak || $node instanceof HardBreak) {
            return false;
        }
        if (
            $node instanceof Text && (
            preg_match('/[{}\[\]`^\\\\\/*~%#|<>!\r\n]/u', $node->value) === 1
            || preg_match('/(?<![A-Za-z0-9])_|_(?![A-Za-z0-9])/u', $node->value) === 1
            || $this->hasUnsafeGeneratedPlus($node->value)
            || str_contains($node->value, '--')
            || (str_contains($node->value, ':::') && substr_count($node->value, ':') > 3)
            || preg_match('/\A(?:[-*] |\d+[.)] )/', $node->value) === 1
            )
        ) {
            return false;
        }
        $lists = $this->nodeRead->nodeLists($node);
        foreach ($this->nodeRead->walkedFields($node) as $field => $value) {
            if ($value instanceof Node && !$this->hasPlainGeneratedText($value)) {
                return false;
            }
            if (!is_array($value)) {
                continue;
            }
            if (!isset($lists[$field]) || count($lists[$field]) !== count($value)) {
                return false;
            }
            foreach ($lists[$field] as $child) {
                if (!$this->hasPlainGeneratedText($child)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * A plus between words or numbers cannot start a pair or a block; every other plus uses repair.
     */
    private function hasUnsafeGeneratedPlus(string $value): bool
    {
        return str_contains($value, '+')
            && str_contains(preg_replace('/[A-Za-z0-9] ?\+ ?[A-Za-z0-9]/', '', $value) ?? $value, '+');
    }
}
