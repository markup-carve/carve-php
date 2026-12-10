<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Ast\NodeWalker;

/**
 * C2-H-215: the roundtrip carriers of expanded snippet uses. Each admitted use is numbered in the order the engine's
 * expansion pass admits it, keyed by the chain of uses whose copies hold it, so a copy written in another order (a note
 * body after the text) carries the engine's number.
 *
 * @internal
 */
final class TypedSnippetCarriers
{
    /**
     * The number of each admitted use, by the object ids of its chain of uses.
     *
     * @var array<string, int>
     */
    private array $numbers = [];

    private int $admitted = 0;

    /**
     * The chain of uses being walked or written, outermost first: object id and number.
     *
     * @var list<array{0: int, 1: int}>
     */
    private array $chain = [];

    /**
     * @param array<string, true> $included The names whose first definition stands in an expanded include.
     */
    public function __construct(private readonly array $included)
    {
    }

    /**
     * The expansion pass admits `$use` where the walk stands, and walks its copy next. A later walk of the same tree
     * keeps the numbers.
     */
    public function admit(SnippetUse $use): void
    {
        $n = $this->numbers[$this->key($use)] ??= ++$this->admitted;
        $this->chain[] = [spl_object_id($use), $n];
    }

    /**
     * Enters the copy of `$use` being written; its number is the one the walk gave it.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode A use the walk did not admit.
     */
    public function enter(SnippetUse $use): int
    {
        $n = $this->numbers[$this->key($use)] ?? throw new UnsupportedNode();
        $this->chain[] = [spl_object_id($use), $n];

        return $n;
    }

    public function leave(): void
    {
        array_pop($this->chain);
    }

    /**
     * The number of the innermost copy being written, or null outside every copy.
     */
    public function current(): ?int
    {
        return $this->chain === [] ? null : $this->chain[count($this->chain) - 1][1];
    }

    /**
     * The carrier attributes of the copy of `$use` numbered `$n`.
     */
    public function attributes(SnippetUse $use, int $n, bool $inline): string
    {
        return ' data-carve-snippet="' . $n . ':' . ($inline ? 'inline' : 'block') . ':$' . $use->name . '"'
            . (isset($this->included[$use->name]) ? ' data-carve-snippet-scope="include"' : '');
    }

    /**
     * The HTML of a copy that renders as one element with the carriers on that element; any other HTML (a degraded
     * link, plain text) gets a span (Expander::carrierText()).
     */
    public function onElement(string $html, string $carriers, bool $link): string
    {
        $opens = $link ? str_starts_with($html, '<a ') || str_starts_with($html, '<a>')
            : str_starts_with($html, '<') && !str_starts_with($html, '</');
        $close = $opens ? strpos($html, '>') : false;
        if ($close === false) {
            return '<span' . $carriers . '>' . $html . '</span>';
        }
        if ($html[$close - 1] === '/') {
            $close--;
        }

        return substr($html, 0, $close) . $carriers . substr($html, $close);
    }

    /**
     * Whether a copy of one node renders as one element (Expander::rendersAsOne()): a link only when no note mark or use
     * inside it can move out behind it.
     */
    public function rendersAsOne(InlineContent $node): bool
    {
        if (
            $node instanceof Emphasis || $node instanceof Strong || $node instanceof Underline || $node instanceof Strike
            || $node instanceof Highlight || $node instanceof Superscript || $node instanceof Subscript
            || $node instanceof Insert || $node instanceof Delete || $node instanceof Span || $node instanceof Code
        ) {
            return true;
        }
        if (!$node instanceof Link) {
            return false;
        }
        foreach ((new NodeWalker($node))->walk() as $inside) {
            if ($inside instanceof FootnoteRef || $inside instanceof InlineFootnote || $inside instanceof SnippetUse) {
                return false;
            }
        }

        return true;
    }

    private function key(SnippetUse $use): string
    {
        $key = '';
        foreach ($this->chain as [$id]) {
            $key .= $id . ':';
        }

        return $key . spl_object_id($use);
    }
}
