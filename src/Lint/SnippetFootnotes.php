<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use LogicException;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Snippet\Expander;

/**
 * Internal engine type.
 *
 * @internal
 */
final class SnippetFootnotes
{
    /**
     * @param \MarkupCarve\Carve\Node $document The authored, resolved document, with includes already expanded if enabled.
     *
     * @throws \LogicException
     *
     * @return array<string, true> Definition file and start offset.
     */
    public static function used(Node $document): array
    {
        $copy = Extensions::copy($document);
        Expander::expand($copy, false);
        $resolution = Resolver::resolve($copy, null, Options::from([], ['parse', 'resolve']), true);
        $facts = $resolution->facts ?? throw new LogicException('Footnote lint resolution has no facts');
        $used = [];
        foreach ($facts->noteMarks as $index) {
            $definition = $facts->nodes[$index]->noteDefinition;
            if ($definition !== null && $definition->start >= 0) {
                $used[($definition->file ?? '') . "\0" . $definition->start] = true;
            }
        }

        return $used;
    }
}
