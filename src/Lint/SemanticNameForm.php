<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Node;

/**
 * C2-X-066: migration notice for the former semantic span name form.
 *
 * @internal
 */
final class SemanticNameForm
{
    /**
     * Former semantic names.
     *
     * @var array<string, true>
     */
    private const NAMES = ['abbr' => true, 'time' => true, 'kbd' => true, 'samp' => true, 'var' => true, 'dfn' => true];

    public static function isName(string $name): bool
    {
        return isset(self::NAMES[$name]);
    }

    public static function check(Node $node, string $path, Context $context): void
    {
        if (!$node instanceof InlineExtension || !self::isName($node->name)) {
            return;
        }
        $range = Support::bounds($node);
        if ($range === null) {
            return;
        }
        [$start, $end] = $range;
        if (substr($context->source, $start, strlen($node->name) + 2) !== ':' . $node->name . '[') {
            return;
        }
        // The last parsed child ends at the matching closer, even when its text contains brackets.
        $last = $node->children[count($node->children) - 1] ?? null;
        $bodyEnd = $last instanceof Node ? (Support::bounds($last)[1] ?? -1) : $start + strlen($node->name) + 2;
        if ($bodyEnd >= $end || ($context->source[$bodyEnd] ?? '') !== ']') {
            return;
        }
        $context->report('deprecated-semantic-name-form', $start, $bodyEnd + 1, $path, ['name' => $node->name]);
    }
}
