<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Raw;
use MarkupCarve\Carve\Extension\Output\Text;

/**
 * A `math` fence as `<div class="math display">\[…\]</div>`, the delimiters KaTeX and MathJax read.
 */
final class MathBlock
{
    /**
     * @param string $language Fence language that marks a display-math block.
     * @param (\Closure(string, bool): string)|null $build Server-side math for static mode (C2-X-052); its HTML is written
     *   unchanged (C2-X-086).
     */
    public static function bundle(string $language = 'math', ?Closure $build = null): Bundle
    {
        $render = static fn (TypedNode $node, RenderHost $host): OutputNode => self::open(
            $node,
            $host,
            new Text('\\[' . FencedRender::source($node) . '\\]'),
        );
        // C2-X-086: the build output is host HTML the host vouches for.
        $static = $build === null ? null : static fn (TypedNode $node, RenderHost $host): OutputNode => self::open(
            $node,
            $host,
            new Raw($build(FencedRender::source($node), true)),
        );

        return new Bundle([
            new ExtensionDefinition(
                'carve.mathBlock',
                '1',
                matcher: new Matcher(BlockExtensionForm::Fence, $language),
                transform: new ClosureTransform(self::transform(...)),
                renderer: new ClosureRenderer($render),
                buildTimeRenderer: $static === null ? null : new ClosureRenderer($static),
                trustedRaw: $static !== null,
            ),
        ]);
    }

    private static function open(TypedNode $node, RenderHost $host, OutputNode $body): Element
    {
        if (!$node instanceof BlockExtension) {
            return new Element('div', [], [$body]);
        }
        $attrs = $node->attrs;
        $role = AuthorAttrs::value($attrs, 'role') === null ? [['role', 'math']] : [];
        $decorated = NodeAttributes::with($attrs, ['math', 'display'], $role);

        return new Element('div', $host->attributes($node->withAttrs($decorated), AttributeMode::Block), [$body]);
    }

    /**
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function transform(Claim $claim): ?TypedNode
    {
        return $claim->form === BlockExtensionForm::Fence
            ? (new FenceExtension('carve.mathBlock', 'application/x-tex', false))->of($claim) : null;
    }
}
