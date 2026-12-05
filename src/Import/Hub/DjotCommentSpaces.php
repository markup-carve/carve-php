<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\Table;
use Djot\Node\Inline\HardBreak;
use Djot\Node\Inline\InlineNode;
use Djot\Node\Inline\SoftBreak;
use Djot\Node\Inline\Text;
use Djot\Node\Node;

/**
 * The space after a Djot braced comment at a block start or after a line break, which the HTML bridge trims: a marker
 * absent from the input carries it through, and the import spells it behind an empty braced comment.
 *
 * @internal
 */
final class DjotCommentSpaces
{
    public static function marker(string $input): ?string
    {
        if (!str_contains($input, '{%')) {
            return null;
        }
        foreach (['Q', 'Z', 'J', 'X'] as $marker) {
            if (!str_contains($input, $marker)) {
                return $marker;
            }
        }
        for ($code = 0xE000; $code <= 0xF8FF; $code++) {
            $marker = mb_chr($code, 'UTF-8');
            if (!str_contains($input, $marker)) {
                return $marker;
            }
        }
        $marker = "\u{E000}\u{E000}";
        while (str_contains($input, $marker)) {
            $marker .= $marker;
        }

        return $marker;
    }

    /**
     * Inside an inline container the bridge keeps a leading space, and an authored one is legal, so only block starts
     * and line starts are marked.
     */
    public static function mark(Node $root, string $marker): void
    {
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node instanceof Table && $node->getCaption() !== null) {
                $pending[] = $node->getCaption();
            }
            $children = $node->getChildren();
            $inline = $node instanceof InlineNode;
            foreach ($children as $at => $child) {
                $pending[] = $child;
                $breaks = $at > 0 && ($children[$at - 1] instanceof SoftBreak || $children[$at - 1] instanceof HardBreak);
                if (($at === 0 ? !$inline : $breaks) && self::leadingSpace($child, $children[$at + 1] ?? null)) {
                    $child->setContent($marker . $child->getContent());
                }
            }
        }
    }

    /**
     * A blank run that ends its line is trailing space, not a comment follower.
     *
     * @phpstan-assert-if-true \Djot\Node\Inline\Text $node
     */
    private static function leadingSpace(Node $node, ?Node $next): bool
    {
        if (!$node instanceof Text || preg_match('/\A[ \t]/', $node->getContent()) !== 1) {
            return false;
        }

        return trim($node->getContent(), " \t") !== ''
            || ($next !== null && !$next instanceof SoftBreak && !$next instanceof HardBreak);
    }

    /**
     * @param array<mixed> $nodes
     * @param string $marker
     *
     * @return array<mixed>
     */
    public static function restore(array $nodes, string $marker): array
    {
        $restored = [];
        $previous = null;
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                $restored[] = $node;

                continue;
            }
            $value = $node['value'] ?? null;
            if (
                ($node['type'] ?? null) === 'text' && is_string($value) && str_starts_with($value, $marker)
                && ($previous === null || $previous === 'soft_break' || $previous === 'hard_break')
            ) {
                $restored[] = ['type' => 'comment', 'form' => 'braced', 'value' => ''];
            }
            $restored[] = self::restoreNode($node, $marker);
            $previous = $node['type'] ?? null;
        }

        return $restored;
    }

    /**
     * @param array<mixed> $node
     * @param string $marker
     *
     * @return array<mixed>
     */
    private static function restoreNode(array $node, string $marker): array
    {
        foreach (['value', 'alt'] as $field) {
            if (is_string($node[$field] ?? null)) {
                $node[$field] = str_replace($marker, '', $node[$field]);
            }
        }
        foreach ($node as $slot => $value) {
            if (!is_array($value) || $slot === 'attributes') {
                continue;
            }
            $node[$slot] = array_is_list($value) ? self::restore($value, $marker) : self::restoreNode($value, $marker);
        }

        return $node;
    }
}
