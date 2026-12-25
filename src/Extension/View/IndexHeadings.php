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
     * The keys of marks whose own file has a note for them.
     *
     * @var array<array-key, true>
     */
    private array $hidden = [];

    private bool $snippets = false;

    public function __construct(
        private readonly Document $view,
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
        // The resolver reads the headings in a note of an included file with those of that file.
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
        // C2-N-092: a snippet copy reads the file of its definition, so with snippets no note is surely hidden.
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
            if ($node instanceof BlockExtension || $node instanceof InlineExtension) {
                // It writes its slots or its fallback, and an index entry is copied into the file of the index.
                ViewRewrite::below($node, function (Node $inside) use ($found): null {
                    $this->add($inside, $found, false);

                    return null;
                }, true);

                return false;
            }
            // C2-N-055: a note of an included file hides the document's note of the same key.
            if (!$node instanceof FootnoteRef || $file->footnote($node->key) === $this->top->footnote($node->key)) {
                $this->add($node, $found, true);
            } else {
                $this->hidden[$node->key] = true;
            }

            return null;
        }, true);
    }

    private function add(Node $node, IndexHeadingText $found, bool $certain): void
    {
        if ($node instanceof FootnoteRef) {
            $found->marks[$node->key] = true;
        }
        $id = $node instanceof Heading ? $node->attrs->id ?? $node->generatedId : null;
        if ($node instanceof Heading && $id !== null) {
            $found->add(Resolver::nfc(Chars::fold($this->plain->of($node->children))), $id, $certain);
        }
    }
}
