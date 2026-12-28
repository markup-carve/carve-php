<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Fragment;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Extension\View\TableOfContents;
use MarkupCarve\Carve\Extension\View\TocPlacement;
use MarkupCarve\Carve\Json\DeepJson;
use function count;
use function is_array;

/**
 * Internal: `carve.toc` and `carve.tocPlacement` with their renderer, the same in both channels (C2-X-052).
 *
 * @internal
 */
final class Toc
{
    /**
     * @var string
     */
    public const TOC = 'carve.toc';

    /**
     * @var string
     */
    public const PLACEMENT = 'carve.tocPlacement';

    public static function clamp(?int $value, int $fallback = 1): int
    {
        return $value === null ? $fallback : min(6, max(1, $value));
    }

    /**
     * @param int $minLevel
     * @param int $maxLevel
     * @param bool $ordered
     * @param string $cssClass
     * @param bool $bottom
     * @param array<string, bool|string> $props
     *
     * @return \MarkupCarve\Carve\Extension\ExtensionDefinition
     */
    public static function tableOfContents(
        int $minLevel,
        int $maxLevel,
        bool $ordered,
        string $cssClass,
        bool $bottom,
        array $props,
    ): ExtensionDefinition {
        $run = new TableOfContents($minLevel, $maxLevel, $ordered, $cssClass, $bottom, $props);

        return new ExtensionDefinition(
            self::TOC,
            '1',
            ['list'],
            renderer: new ClosureRenderer(self::renderToc(...)),
            buildTimeRenderer: new ClosureRenderer(self::renderToc(...)),
            documentTransform: $run,
        );
    }

    public static function placement(): ExtensionDefinition
    {
        return new ExtensionDefinition(
            self::PLACEMENT,
            '1',
            ['title', 'body', 'list'],
            renderer: new ClosureRenderer(self::renderPlacement(...)),
            buildTimeRenderer: new ClosureRenderer(self::renderPlacement(...)),
            documentTransform: new TocPlacement(),
        );
    }

    private static function navName(RenderHost $host, BlockExtension $node): ?Attribute
    {
        $authored = AuthorAttrs::value($node->attrs, 'aria-label') !== null
            || AuthorAttrs::value($node->attrs, 'aria-labelledby') !== null;
        $label = $host->labels->tocNav ?? 'Table of contents';

        return $authored || $label === '' ? null : new Attribute('aria-label', $label);
    }

    public static function renderToc(TypedNode $node, RenderHost $host): OutputNode
    {
        if (!$node instanceof BlockExtension) {
            return new Fragment();
        }
        $list = $host->blocks((new ContentKinds($node->slots?->items['list'] ?? []))->blocks(), $host->blockDepth + 1);
        $close = new Text("\n" . str_repeat('  ', $host->blockDepth));
        $attributes = $host->attributes($node, AttributeMode::Block);
        if (self::flag($node, 'collapsible')) {
            $summary = (new Props($node->props))->string('summary') ?? 'Table of Contents';
            if (self::flag($node, 'open') && !self::has($attributes, 'open')) {
                $attributes[] = new Attribute('open', true);
            }

            return new Element('details', $attributes, [
                new Text("\n" . str_repeat('  ', $host->blockDepth + 1)),
                new Element('summary', [], [new Text($summary)]),
                new Text("\n"),
                $list,
                $close,
            ]);
        }
        $name = self::navName($host, $node);
        if ($name !== null) {
            $attributes[] = $name;
        }

        return new Element('nav', $attributes, [new Text("\n"), $list, $close]);
    }

    public static function renderPlacement(TypedNode $node, RenderHost $host): OutputNode
    {
        if (!$node instanceof BlockExtension) {
            return new Fragment();
        }
        $slots = $node->slots->items ?? [];
        $body = $slots['body'] ?? [];
        $list = $slots['list'] ?? [];
        [$head, $name] = self::placementHead($node, $slots['title'] ?? [], $host);
        $attributes = $host->attributes($node, AttributeMode::Block);
        if ($name !== null) {
            $attributes[] = $name;
        }
        $inner = [];
        if ($head !== [] || $list !== []) {
            $pad = str_repeat('  ', $host->blockDepth + 1);
            $inner[] = new Text("\n");
            foreach ($head as $at => $line) {
                $inner[] = new Text($pad);
                $inner[] = $line;
                if ($at < count($head) - 1 || $list !== []) {
                    $inner[] = new Text("\n");
                }
            }
            if ($list !== []) {
                $inner[] = $host->blocks((new ContentKinds($list))->blocks(), $host->blockDepth + 1);
            }
            $inner[] = new Text("\n" . str_repeat('  ', $host->blockDepth));
        }
        $nav = new Element('nav', $attributes, $inner);
        if ($body === []) {
            return $nav;
        }

        $blocks = $host->blocks((new ContentKinds($body))->blocks(), $host->blockDepth);

        return new Fragment([$blocks, new Text("\n" . str_repeat('  ', $host->blockDepth)), $nav]);
    }

    /**
     * @param array<\MarkupCarve\Carve\Extension\Output\Attribute> $attributes
     * @param string $name
     */
    private static function has(array $attributes, string $name): bool
    {
        foreach ($attributes as $attribute) {
            if (strtolower($attribute->name) === $name) {
                return true;
            }
        }

        return false;
    }

    private static function flag(BlockExtension $node, string $key): bool
    {
        $decoded = $node->props === null ? null : DeepJson::decode($node->props->json, true);

        return is_array($decoded) && ($decoded[$key] ?? false) === true;
    }

    /**
     * The title and label lines of a placed table, and the attribute that names its nav.
     *
     * @param \MarkupCarve\Carve\Ast\Node\BlockExtension $node
     * @param array<\MarkupCarve\Carve\Ast\Node> $title
     * @param \MarkupCarve\Carve\Extension\RenderHost $host
     *
     * @return array{0: array<\MarkupCarve\Carve\Extension\Output\Element>, 1: \MarkupCarve\Carve\Extension\Output\Attribute|null}
     */
    private static function placementHead(BlockExtension $node, array $title, RenderHost $host): array
    {
        $head = [];
        $name = self::navName($host, $node);
        if ($title !== []) {
            $attributes = [new Attribute('class', 'admonition-title')];
            if ($name !== null) {
                $id = $host->nextId('toc-title');
                $name = new Attribute('aria-labelledby', $id);
                $attributes[] = new Attribute('id', $id);
            }
            $head[] = new Element('p', $attributes, [$host->inlines((new ContentKinds($title))->inlines())]);
        }
        $label = (new Props($node->props))->string('label');
        if ($label !== null && $label !== '') {
            $head[] = new Element('p', [new Attribute('class', 'div-label')], [new Text($label)]);
        }

        return [$head, $name];
    }
}
