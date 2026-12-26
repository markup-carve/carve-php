<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Html\Typed\TypedViewScope;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Resolver;
use function strlen;

/**
 * C2-I-084: the destinations of the references that only a heading resolves. A heading belongs to every file.
 *
 * @internal
 */
final class IndexHeadings
{
    /**
     * What each folded heading text resolves to, null until a lookup asks for it.
     *
     * @var array<string, \MarkupCarve\Carve\Extension\View\IndexTarget>|null
     */
    private ?array $targets = null;

    /**
     * @var array<string, \MarkupCarve\Carve\Extension\View\IndexTarget|null>
     */
    private array $found = [];

    private readonly TypedViewScope $top;

    /**
     * The keys of parsed marks whose own file has a note for them.
     *
     * @var array<array-key, true>
     */
    private array $hidden = [];

    private bool $snippets = false;

    /**
     * The headings of the notes that includes bring, which are read after those of the body (C2-H-087).
     *
     * @var list<\MarkupCarve\Carve\Extension\View\IndexHeadingText>
     */
    private array $includedNotes = [];

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $view
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $shown What the entries of the index show.
     * @param \MarkupCarve\Carve\Html\Typed\TypedPlainText $plain
     * @param \MarkupCarve\Carve\EngineOptions $options
     */
    public function __construct(
        private readonly Document $view,
        private readonly array $shown,
        private readonly TypedPlainText $plain,
        private readonly EngineOptions $options,
    ) {
        $this->top = new TypedViewScope($view->children);
    }

    public function target(string $key): ?IndexTarget
    {
        if (!array_key_exists($key, $this->found)) {
            $this->targets ??= $this->read();
            $this->found[$key] = $this->targets === [] ? null : $this->targets[$this->folded($key)] ?? null;
        }

        return $this->found[$key];
    }

    private function folded(string $key): string
    {
        $nodes = InlineRunner::parse($key, [0, strlen($key)], new InlineContext());

        return Resolver::nfc(Chars::fold(PlainText::of($nodes, quotes: $this->options->textQuotes())));
    }

    /**
     * The first heading of each text in the body. Where one stands in an extension or in a used note, the final render
     * decides which heading wins and whether one does: the id that writes the most bytes bounds it.
     *
     * @return array<string, \MarkupCarve\Carve\Extension\View\IndexTarget>
     */
    private function read(): array
    {
        $notes = [];
        $blocks = [];
        foreach ($this->view->children as $block) {
            if (!$block instanceof Footnote) {
                $blocks[] = $block;
            } else {
                $notes[$block->key] ??= $block;
            }
        }
        $body = new IndexHeadingText();
        $this->collect($blocks, $body, $this->top);
        // An entry copies the marks of its term into the file of each index.
        $this->held(new Paragraph($this->shown), $body);
        // C2-N-092: a transform may give a snippet copy a position, so with a definition no note is surely hidden.
        $marks = $body->marks + ($this->snippets ? $this->hidden : []);
        $pending = $notes === [] ? [] : array_keys($marks);
        while ($pending !== []) {
            $key = array_pop($pending);
            if (!isset($notes[$key])) {
                continue;
            }
            $own = new IndexHeadingText();
            $this->collect($notes[$key]->children, $own, $this->top);
            unset($notes[$key]);
            $body->addNote($own);
            array_push($pending, ...array_keys($own->marks));
        }
        foreach ($this->includedNotes as $own) {
            $body->addNote($own);
        }

        return $body->targets();
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\BlockContent> $blocks The blocks of one file, or of a note in it.
     * @param \MarkupCarve\Carve\Extension\View\IndexHeadingText $found
     * @param \MarkupCarve\Carve\Html\Typed\TypedViewScope $file
     */
    private function collect(array $blocks, IndexHeadingText $found, TypedViewScope $file): void
    {
        ViewRewrite::document(new Document($blocks), function (Node $node) use ($found, $file): ?false {
            if ($node instanceof SnippetDefinition) {
                $this->snippets = true;

                return false;
            }
            if ($node instanceof IncludeNode && $node->children !== null) {
                $this->collect($node->children, $found, new TypedViewScope($node->children, $file));

                return false;
            }
            if ($node instanceof Footnote && $file !== $this->top) {
                if ($file->footnote($node->key) === $node) {
                    $own = new IndexHeadingText();
                    $this->collect($node->children, $own, $file);
                    $this->includedNotes[] = $own;
                    $found->marks += $own->marks;
                }

                return false;
            }
            if ($node instanceof BlockExtension || $node instanceof InlineExtension) {
                return $this->held($node, $found);
            }
            // C2-N-055: a note of an included file hides the document's note of the same key, but not from a snippet copy
            // (C2-N-092). Only a parsed mark has a position; the definition of the copy may be gone from the view.
            $isHidden = $node instanceof FootnoteRef && $node->pos !== null
                && $file->footnote($node->key) !== $this->top->footnote($node->key);
            if (!$isHidden) {
                $this->add($node, $found, IndexHeadingPlace::Body);
            } elseif ($node instanceof FootnoteRef) {
                $this->hidden[$node->key] = true;
            }

            return null;
        }, true);
    }

    /**
     * An extension writes its slots or its fallback, and an index entry is copied into the file of the index.
     */
    private function held(Node $holder, IndexHeadingText $found): false
    {
        ViewRewrite::below($holder, function (Node $inside) use ($found): null {
            $this->add($inside, $found, IndexHeadingPlace::Extension);

            return null;
        }, true);

        return false;
    }

    private function add(Node $node, IndexHeadingText $found, IndexHeadingPlace $place): void
    {
        if ($node instanceof FootnoteRef) {
            $found->marks[$node->key] = true;
        }
        $id = $node instanceof Heading ? $node->attrs->id ?? $node->generatedId : null;
        if ($node instanceof Heading && $id !== null) {
            $found->add(Resolver::nfc(Chars::fold($this->plain->of($node->children))), $id, $place);
        }
    }
}
