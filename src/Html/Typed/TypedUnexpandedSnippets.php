<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Enum\SnippetMode;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Diagnostics\Message;
use MarkupCarve\Carve\Extension\View\ViewRewrite;
use MarkupCarve\Carve\Html\RenderLoss;
use MarkupCarve\Carve\Snippet\Syntax;
use WeakMap;

/**
 * C2-N-095 on readonly nodes: in a view a document transform returned, a snippet use is written as its source text and
 * a snippet definition the transform added enters no registry; each reports `snippet-unexpanded-transform`.
 *
 * @internal
 */
final class TypedUnexpandedSnippets
{
    /**
     * @var string
     */
    private const CODE = 'snippet-unexpanded-transform';

    /**
     * The definitions of the view the transforms were handed.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\SnippetDefinition, true>
     */
    private WeakMap $authored;

    /**
     * Their positions: a transform that edits a definition with `with...()` keeps its position, and its mark.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Value\Position, true>
     */
    private WeakMap $positions;

    /**
     * The losses of the last rewrite, in document order.
     *
     * @var array<\MarkupCarve\Carve\Html\RenderLoss>
     */
    public array $losses = [];

    /**
     * The view the transforms were handed defines a snippet in an expanded include, whose copies resolve in the scopes
     * around that file (C2-N-092).
     */
    public bool $included = false;

    public function __construct(Document $view)
    {
        $this->authored = new WeakMap();
        $this->positions = new WeakMap();
        foreach ($this->topDefinitions($view, $this->included) as $definition) {
            $this->authored[$definition] = true;
            if ($definition->pos !== null) {
                $this->positions[$definition->pos] = true;
            }
        }
    }

    /**
     * The view with each use spelled; a definition that is not an authored one among the blocks of the document or of
     * an expanded include is reported.
     */
    public function rewrite(Document $view): Document
    {
        $this->losses = [];
        $top = new WeakMap();
        $included = false;
        foreach ($this->topDefinitions($view, $included) as $definition) {
            $top[$definition] = true;
        }

        return ViewRewrite::document($view, function (Node $node) use ($top): Node|false|null {
            if ($node instanceof SnippetUse) {
                $spelled = $this->spelled($node);
                $this->losses[] = $this->loss($spelled, $node->pos);

                return $spelled;
            }
            if (!$node instanceof SnippetDefinition) {
                return null;
            }
            if (!isset($top[$node]) || !$this->isAuthored($node)) {
                $this->losses[] = $this->loss($node, $node->pos);
            }

            return false;
        }, true, false);
    }

    private function isAuthored(SnippetDefinition $definition): bool
    {
        return isset($this->authored[$definition]) || ($definition->pos !== null && isset($this->positions[$definition->pos]));
    }

    /**
     * C2-N-093: the use written as its source spelling, at its range.
     */
    private function spelled(SnippetUse $use): Text|Paragraph
    {
        $text = new Text(Syntax::spelling($use->name), pos: $use->pos);

        return $use->mode === SnippetMode::Block ? new Paragraph([$text], pos: $use->pos) : $text;
    }

    private function loss(Node $at, ?Position $pos): RenderLoss
    {
        return new RenderLoss(self::CODE, 'warning', Message::fill(self::CODE), $pos?->file, null, [], null, $at);
    }

    /**
     * The definitions among the blocks of the document and of each expanded include.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $view
     * @param bool $included Set when an expanded include holds one.
     *
     * @return array<\MarkupCarve\Carve\Ast\Generated\SnippetDefinition>
     */
    private function topDefinitions(Document $view, bool &$included): array
    {
        $out = [];
        $lists = [$view->children];
        ViewRewrite::visit($view, static function (Node $node) use (&$lists): void {
            if ($node instanceof IncludeNode && $node->children !== null) {
                $lists[] = $node->children;
            }
        }, true);
        foreach ($lists as $at => $list) {
            foreach ($list as $node) {
                if ($node instanceof SnippetDefinition) {
                    $out[] = $node;
                    $included = $included || $at > 0;
                }
            }
        }

        return $out;
    }
}
