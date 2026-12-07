<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;

/**
 * Provisional. A `math` fence as `<div class="math display">\[…\]</div>`, the delimiters KaTeX and MathJax read.
 */
final class MathBlock
{
    /**
     * @param string $language Fence language that marks a display-math block.
     * @param (\Closure(string, bool): string)|null $build Server-side math for static mode (C2-X-052).
     */
    public static function bundle(string $language = 'math', ?Closure $build = null): Bundle
    {
        $render = static fn (TypedNode $node, RenderHost $host): string => self::open($node, $host)
            . '\\[' . RenderHost::escapeText(FencedRender::source($node)) . '\\]</div>';
        $static = $build === null ? null : static fn (TypedNode $node, RenderHost $host): string => self::open($node, $host)
            . $build(FencedRender::source($node), true) . '</div>';

        return new Bundle([
            new ExtensionDefinition(
                'carve.mathBlock',
                '1',
                matcher: ['form' => 'fence', 'name' => $language],
                transform: new EngineTransform(self::transform(...)),
                renderer: new ClosureRenderer($render),
                buildTimeRenderer: $static === null ? null : new ClosureRenderer($static),
            ),
        ]);
    }

    private static function open(TypedNode $node, RenderHost $host): string
    {
        if (!$node instanceof BlockExtension) {
            return '<div>';
        }
        $attrs = $node->attrs;
        $role = AuthorAttrs::value($attrs, 'role') === null ? [['role', 'math']] : [];
        $decorated = NodeAttributes::with($attrs, ['math', 'display'], $role);

        return '<div' . $host->attributes($node->withAttrs($decorated)) . '>';
    }

    /**
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function transform(Claim $claim): ?Node
    {
        if ($claim->form !== 'fence') {
            return null;
        }
        $node = new Node('block_extension', []);
        $node->f['name'] = 'carve.mathBlock';
        $node->f['version'] = '1';
        $node->f['payload'] = [['format' => 'application/x-tex', 'value' => PlainText::str($claim->engineNode->f['value'] ?? '')]];
        $node->f['fallback'] = [FencedRender::bareFallback($claim->engineNode)];

        return $node;
    }
}
