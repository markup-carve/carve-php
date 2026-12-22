<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;

/**
 * The standard extensions `carve.tabs` and `carve.tab` (C2-X-039 to C2-X-048).
 */
final class Tabs
{
    /**
     * The registrations of `carve.tab` and `carve.tabs` with the tabs renderer in `$mode`; the static channel writes
     * every panel. `Tabs::bundle()->withoutRenderers()` keeps the fallback.
     */
    public static function bundle(TabsMode $mode = TabsMode::Css): Bundle
    {
        $tab = new ExtensionDefinition('carve.tab', '1', ['title', 'body'], parent: new ParentSlot('carve.tabs', 'tabs'));
        $tabs = new ExtensionDefinition(
            'carve.tabs',
            '1',
            ['tabs'],
            matcher: new Matcher(BlockExtensionForm::Div, 'tabs'),
            transform: new ClosureTransform(self::transform(...)),
            renderer: new TabsRenderer($mode === TabsMode::Aria ? TabsView::Aria : TabsView::Css),
            buildTimeRenderer: new TabsRenderer(TabsView::Static),
        );

        return new Bundle([$tab, $tabs]);
    }

    /**
     * C2-X-040 to C2-X-042: a `tabs` div whose body is one or more `tab` divs with a nonempty quoted title.
     *
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function transform(Claim $claim): ?BlockExtension
    {
        $tabs = $claim->typedNode();
        if ($claim->form !== BlockExtensionForm::Div || !$tabs instanceof Div || $tabs->children === []) {
            return null;
        }
        $plain = new TypedPlainText(false, null);
        foreach ($tabs->children as $div) {
            if (
                !$div instanceof Div || $claim->divName($div) !== 'tab' || $div->title === null
                || trim($plain->of($div->title)) === ''
            ) {
                return null;
            }
        }
        $slot = [];
        $fallback = [];
        foreach ($tabs->children as $div) {
            $tab = self::tab($div, $claim);
            $slot[] = $tab;
            array_push($fallback, ...$tab->fallback);
        }

        return new BlockExtension(
            [],
            'carve.tabs',
            $fallback,
            '1',
            slots: new NodeSlots(['tabs' => $slot]),
            attrs: $claim->divAttrs($tabs->attrs),
        );
    }

    private static function tab(Div $div, Claim $claim): BlockExtension
    {
        $title = array_values(array_filter($div->title ?? [], static fn (object $n): bool => $n instanceof Node));
        $body = array_values(array_filter($div->children, static fn (object $n): bool => $n instanceof Node));
        $fallback = $title === [] ? [] : [new Paragraph([new Strong($title)])];

        return new BlockExtension(
            [],
            'carve.tab',
            [...$fallback, ...$div->children],
            '1',
            slots: new NodeSlots($title === [] ? ['body' => $body] : ['title' => $title, 'body' => $body]),
            attrs: $claim->divAttrs($div->attrs),
            pos: $div->pos,
            lang: $div->lang,
            source: $claim->divSourceOf($div, 'tab'),
        );
    }
}
