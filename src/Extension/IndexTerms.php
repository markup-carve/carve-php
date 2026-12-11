<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\View\IndexTransform;

/**
 * Invisible `:index[term]` markers (`carve.indexTerm`), collected into a sorted list by a `::: index`
 * directive (`carve.index`).
 */
final class IndexTerms
{
    /**
     * @var string
     */
    public const MARKER = 'carve.indexTerm';

    /**
     * @var string
     */
    public const INDEX = 'carve.index';

    /**
     * @param string $backrefLabel The leading words of a back-link's accessible name.
     */
    public static function bundle(string $backrefLabel = 'Back to'): Bundle
    {
        return new Bundle(
            [self::markerDefinition(), Apparatus::directiveDefinition(self::INDEX, Apparatus::body(...))],
            [
                new DocumentTransform(
                    'index',
                    new IndexTransform($backrefLabel),
                ),
            ],
        );
    }

    public static function markerDefinition(): ExtensionDefinition
    {
        return new ExtensionDefinition(
            self::MARKER,
            '1',
            ['term'],
            matcher: new Matcher(InlineExtensionForm::Inline, 'index'),
            transform: new ClosureTransform(static function (Claim $claim): ?InlineExtension {
                $core = $claim->typedNode();
                if ($claim->form !== InlineExtensionForm::Inline || !$core instanceof InlineExtension) {
                    return null;
                }
                $term = array_values(array_filter($core->children, static fn (object $n): bool => $n instanceof TypedNode));

                // The marker is invisible: it gives no text (C2-H-143), so its fallback is empty.
                return new InlineExtension(
                    [],
                    self::MARKER,
                    '1',
                    slots: $term === [] ? null : new NodeSlots(['term' => $term]),
                    fallback: [],
                );
            }),
            renderer: new ClosureRenderer(self::renderMarker(...)),
            buildTimeRenderer: new ClosureRenderer(self::renderMarker(...)),
        );
    }

    /**
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function renderMarker(TypedNode $node, RenderHost $host): OutputNode
    {
        $id = $node instanceof InlineExtension ? (new Props($node->props))->string('id') : null;
        $class = new Attribute('class', 'index-term');

        // A marker the transform did not count, as in a note, has no id, so the index never points at it.
        return new Element('span', $id !== null ? [new Attribute('id', $id), $class] : [$class]);
    }
}
