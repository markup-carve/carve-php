<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\View\IncludeScope;
use MarkupCarve\Carve\Extension\View\ViewRewrite;

/**
 * C2-N-054 on readonly nodes: the included files a node was read from, innermost first, by the file of its position.
 * A snippet copy keeps the position of its definition, so it reads the definitions around the definition's file, as
 * an engine copy keeps the definition's include chain. A node without a position, or of the main file, has none.
 *
 * @internal
 */
final class TypedIncludeScope implements IncludeScope
{
    /**
     * @var array<string, list<string>>|null
     */
    private ?array $chains = null;

    public function __construct(private readonly Document $view)
    {
    }

    /**
     * @return list<string>
     */
    public function chain(Node $node): array
    {
        $file = property_exists($node, 'pos') ? $node->pos?->file : null;
        if (!is_string($file)) {
            return [];
        }
        $this->chains ??= $this->chains();

        return $this->chains[$file] ?? [$file];
    }

    /**
     * The chain of each file an expanded include of the view holds.
     *
     * @return array<string, list<string>>
     */
    private function chains(): array
    {
        $chains = [];
        ViewRewrite::document($this->view, static function (Node $node) use (&$chains): ?Node {
            if (!$node instanceof IncludeNode || $node->file === null) {
                return null;
            }
            $outerFile = $node->pos?->file;
            $chains[$node->file] ??= [$node->file, ...is_string($outerFile) ? $chains[$outerFile] ?? [$outerFile] : []];

            return null;
        }, true);

        return $chains;
    }
}
