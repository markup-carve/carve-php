<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Fragment;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\View\CoreFallback;
use MarkupCarve\Carve\Extension\View\GlossaryTransform;

/**
 * `:term[word]` (`carve.term`) links a use to its entry in a `::: glossary` description list
 * (`carve.glossary`).
 */
final class Glossary
{
    /**
     * @var string
     */
    public const TERM = 'carve.term';

    /**
     * @var string
     */
    public const GLOSSARY = 'carve.glossary';

    public static function bundle(): Bundle
    {
        return new Bundle(
            [self::termDefinition(), Apparatus::directiveDefinition(self::GLOSSARY, Apparatus::body(...))],
            [new DocumentTransform('glossary', new GlossaryTransform())],
        );
    }

    public static function termDefinition(): ExtensionDefinition
    {
        return new ExtensionDefinition(
            self::TERM,
            '1',
            ['text'],
            matcher: new Matcher(InlineExtensionForm::Inline, 'term'),
            transform: new ClosureTransform(static function (Claim $claim): ?InlineExtension {
                $core = $claim->typedNode();
                if ($claim->form !== InlineExtensionForm::Inline || !$core instanceof InlineExtension) {
                    return null;
                }
                $slot = array_values(array_filter($core->children, static fn (object $n): bool => $n instanceof TypedNode));

                return new InlineExtension(
                    [],
                    self::TERM,
                    '1',
                    slots: $slot === [] ? null : new NodeSlots(['text' => $slot]),
                    fallback: (new CoreFallback(positions: false))->of($core->children, InlineContent::class),
                );
            }),
            renderer: new ClosureRenderer(self::renderTerm(...)),
            buildTimeRenderer: new ClosureRenderer(self::renderTerm(...)),
        );
    }

    private static function renderTerm(TypedNode $node, RenderHost $host): OutputNode
    {
        if (!$node instanceof InlineExtension) {
            return new Fragment();
        }
        $text = $host->inlines((new ContentKinds($node->slots->items['text'] ?? []))->inlines());
        $href = (new Props($node->props))->string('href');
        // The glossary target wins over an authored `href`, so the link has one.
        if ($href !== null) {
            $attrs = Apparatus::inlineAttributes(
                $node,
                $host,
                'term',
                static fn (string $key): bool => strtolower($key) === 'href',
            );

            return new Element('a', [new Attribute('href', $href), ...$attrs], [$text]);
        }

        return new Element('span', Apparatus::inlineAttributes($node, $host, 'term', static fn (): bool => false), [$text]);
    }
}
