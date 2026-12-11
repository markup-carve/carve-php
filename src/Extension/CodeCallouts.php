<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Fragment;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text as OutText;
use MarkupCarve\Carve\Extension\View\CodeCalloutsTransform;
use function array_slice;
use function count;
use function is_string;

/**
 * `<n>` markers that end a code line become callout bubbles, and a following `<n> text` paragraph their
 * list: a document transform (C2-X-053, C2-X-054) that inserts `carve.codeCallouts.code` and `carve.codeCallouts.list`.
 */
final class CodeCallouts
{
    /**
     * @var string
     */
    public const CODE = 'carve.codeCallouts.code';

    /**
     * @var string
     */
    public const LIST = 'carve.codeCallouts.list';

    /**
     * @var string
     */
    private const MARKER = '/<(\d+)>[ \t]*$/';

    /**
     * @var string
     */
    private const ITEM = '/^<(\d+)> /';

    public static function bundle(): Bundle
    {
        // Both channels write the same self-contained HTML (C2-X-052).
        return new Bundle(
            [
                new ExtensionDefinition(
                    self::CODE,
                    '1',
                    renderer: new ClosureRenderer(self::renderCode(...)),
                    buildTimeRenderer: new ClosureRenderer(self::renderCode(...)),
                ),
                new ExtensionDefinition(
                    self::LIST,
                    '1',
                    ['lines'],
                    renderer: new ClosureRenderer(self::renderList(...)),
                    buildTimeRenderer: new ClosureRenderer(self::renderList(...)),
                ),
            ],
            [new DocumentTransform('carve.codeCallouts', new CodeCalloutsTransform())],
        );
    }

    /**
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function renderCode(TypedNode $node, RenderHost $host): OutputNode
    {
        $body = [];
        foreach (explode("\n", self::payload($node)) as $at => $line) {
            if ($at > 0) {
                $body[] = new OutText("\n");
            }
            if (preg_match(self::MARKER, $line, $m, PREG_OFFSET_CAPTURE) !== 1) {
                $body[] = new OutText($line);

                continue;
            }
            $before = substr($line, 0, $m[0][1]);
            $n = $m[1][0];
            $body[] = new OutText($before);
            $body[] = new Element('b', [new Attribute('class', 'callout'), new Attribute('data-callout', $n)], [new OutText($n)]);
        }
        $language = $node instanceof BlockExtension ? (new Props($node->props))->string('language') : null;
        $code = $language !== null ? [new Attribute('class', 'language-' . $language)] : [];

        return new Element('pre', $host->attributes($node, AttributeMode::Block), [new Element('code', $code, $body)]);
    }

    /**
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function renderList(TypedNode $node, RenderHost $host): OutputNode
    {
        if (!$node instanceof BlockExtension) {
            return new Fragment();
        }
        $items = [];
        foreach (self::typedLines($node->slots?->items['lines'] ?? []) as $line) {
            $head = $line[0];
            if (!$head instanceof Text) {
                continue;
            }
            preg_match(self::ITEM, $head->value, $m);
            $first = $head->withValue((string)preg_replace(self::ITEM, '', $head->value));
            $text = $host->inlines((new ContentKinds([$first, ...array_slice($line, 1)]))->inlines());
            $items[] = new Element('li', [new Attribute('value', $m[1] ?? '')], [$text]);
        }
        $attributes = $host->attributes($node->withAttrs(AuthorAttrs::withClass($node->attrs, 'callouts')), AttributeMode::Block);

        return new Element('ol', $attributes, $items);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $children
     *
     * @return array<array<\MarkupCarve\Carve\Ast\Node>>
     */
    private static function typedLines(array $children): array
    {
        $lines = [[]];
        foreach ($children as $child) {
            if ($child instanceof SoftBreak) {
                $lines[] = [];
            } else {
                $lines[count($lines) - 1][] = $child;
            }
        }

        return array_values(array_filter($lines));
    }

    private static function payload(TypedNode $node): string
    {
        $item = $node instanceof BlockExtension ? $node->payload[0] ?? null : null;
        $value = $item === null ? null : json_decode($item->value->json, true, 512, JSON_THROW_ON_ERROR);

        return is_string($value) ? $value : '';
    }
}
