<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\TypedPlainText;

/**
 * The target of each heading key of a read-back document: the document's headings first, then those in the notes
 * its references reach, each heading text taking its first heading's id.
 *
 * @internal
 */
final class HeadingTargets
{
    /**
     * @var array<string, string|null>
     */
    private array $headings = [];

    /**
     * @var list<\MarkupCarve\Carve\Ast\Generated\Footnote|\MarkupCarve\Carve\Ast\Generated\InlineFootnote>
     */
    private array $notes = [];

    /**
     * @var array<int, true>
     */
    private array $seen = [];

    private TypedPlainText $plain;

    /**
     * @param array<string, \MarkupCarve\Carve\Ast\Generated\Footnote> $definitions The note definitions by folded key.
     * @param \MarkupCarve\Carve\Ast\NodeWalker $walker
     */
    public function __construct(private readonly array $definitions, private readonly NodeWalker $walker)
    {
        $this->plain = new TypedPlainText();
    }

    public function scan(Node $root): void
    {
        $this->walk($root);
        for ($at = 0; isset($this->notes[$at]); $at++) {
            foreach ($this->notes[$at]->children as $child) {
                if ($child instanceof Node) {
                    $this->walk($child);
                }
            }
        }
    }

    /**
     * @return array<string, string|null>
     */
    public function headings(): array
    {
        return $this->headings;
    }

    private function walk(Node $root): void
    {
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node instanceof Footnote || $node instanceof SnippetDefinition) {
                continue;
            }
            if ($node instanceof FootnoteRef) {
                $this->queue($this->definitions[Chars::fold($node->key)] ?? null);

                continue;
            }
            if ($node instanceof InlineFootnote) {
                $this->queue($node);

                continue;
            }
            if ($node instanceof Heading) {
                $this->record($node);
            }
            $children = $this->walker->children($node);
            for ($at = count($children) - 1; $at >= 0; $at--) {
                $pending[] = $children[$at];
            }
        }
    }

    private function queue(Footnote|InlineFootnote|null $note): void
    {
        if ($note === null || isset($this->seen[spl_object_id($note)])) {
            return;
        }
        $this->seen[spl_object_id($note)] = true;
        $this->notes[] = $note;
    }

    private function record(Heading $node): void
    {
        $inlines = [];
        foreach ($node->children as $child) {
            if ($child instanceof Node) {
                $inlines[] = $child;
            }
        }
        $key = Resolver::nfc(Chars::fold($this->plain->of($inlines)));
        if ($key === '' || array_key_exists($key, $this->headings)) {
            return;
        }
        $id = $node->attrs->id ?? $node->generatedId;
        $this->headings[$key] = $id !== null ? '#' . $id : null;
    }
}
