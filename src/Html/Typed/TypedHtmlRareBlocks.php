<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\ParagraphRole;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\ThematicBreak;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\OwnLines;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\QuoteBody;
use MarkupCarve\Carve\Html\RenderLog;

/**
 * A cohesive part of the typed HTML renderer.
 *
 * @internal
 */
trait TypedHtmlRareBlocks
{
    /**
     * C2-X-052: with nothing registered, no renderer claims an extension node, which writes its fallback.
     */
    private ?TypedExtensionRenderer $unclaimed = null;

    public function extensions(): TypedExtensionRenderer
    {
        return $this->inline->extensionRenderer
            ?? $this->unclaimed ??= new TypedExtensionRenderer($this, $this->inline, $this->aw, $this->log, $this->figures);
    }

    /**
     * The HTML of `$doc`, or null when a node or an option needs the engine renderer, or when a loss occurs while
     * losses are reported. `$doc` must be resolved with the heading ids of the options (an unchanged `parse()` result);
     * nothing here resolves it again.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param bool $includes The document may hold expanded includes; a typed parse never does.
     * @param bool $lossless Give up on any loss, as under `strictLosses`, so the caller can report none.
     * @param \MarkupCarve\Carve\Block\OwnLines|null $ownLines The own lines of the captioned blocks of a source render.
     * @param bool $snippets False when the parse saw no snippet definition or use.
     * @param \MarkupCarve\Carve\Html\Typed\TypedResolution|null $resolution The results of a view a document
     *   transform changed, in place of those the parse wrote into the nodes.
     * @param \MarkupCarve\Carve\Ast\Node\Document|null $targets The tree `$doc` is a fragment of: its
     *   cross-reference targets (C2-H-219).
     */
    public function render(
        Document $doc,
        bool $includes = true,
        bool $lossless = false,
        ?OwnLines $ownLines = null,
        bool $snippets = true,
        ?TypedResolution $resolution = null,
        ?Document $targets = null,
    ): ?string {
        $out = $this->renderLogged($doc, $includes, $lossless, $ownLines, $snippets, $resolution, $targets);

        return $out === null || ($this->strict && $out->losses !== []) ? null : $out->html;
    }

    /**
     * C2-H-016: the position of the block inside the figure of a captioned block, below its attribute lines in a
     * source render.
     */
    public function ownPosition(?Position $pos): ?Position
    {
        return $this->ownLines?->of($pos) ?? $pos;
    }

    /**
     * C2-N-090, C2-H-214: a definition writes nothing at its place, a block use the paragraph of its copy.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function snippet(SnippetDefinition|SnippetUse $node, int $depth): ?string
    {
        $snippets = $this->inline->snippets ?? throw new UnsupportedNode();

        return $node instanceof SnippetUse ? $this->paragraph($snippets->paragraph($node), $depth, false) : $snippets->definition();
    }

    /**
     * A paragraph at its place among blocks, followed by the long descriptions of the images it wrote (C2-H-080).
     */
    public function paragraphBlock(Paragraph $node, int $depth, ?QuoteBody $quote = null): ?string
    {
        $from = count($this->inline->longImages);
        $html = $this->log->currentTyped === $node
            ? $this->paragraphOf($node, $depth, false) : $this->paragraph($node, $depth, false);

        if (count($this->inline->longImages) === $from) {
            return $html;
        }
        $images = $this->inline->takeLongImages($from);
        if ($quote !== null) {
            $quote->describe($depth, fn (int $at): ?string => $this->figures->withLongDescriptions(null, $images, $at));

            return $html;
        }

        return $this->figures->withLongDescriptions($html, $images, $depth);
    }

    /**
     * C2-H-205: the losses of a paragraph name it on every path that writes it.
     */
    public function paragraph(Paragraph $node, int $depth, bool $bare): ?string
    {
        if (!$this->log->tracking) {
            return $this->paragraphOf($node, $depth, $bare);
        }
        $previous = $this->log->currentTyped;
        $from = count($this->log->losses);
        $this->log->currentTyped = $node;
        $html = $this->paragraphOf($node, $depth, $bare);
        $this->log->currentTyped = $previous;
        if (count($this->log->losses) > $from + 1) {
            $this->log->attributesFirst($node, $from);
        }

        return $html;
    }

    /**
     * C2-H-018 to C2-H-020: a paragraph of only line breaks writes nothing.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function paragraphOf(Paragraph $node, int $depth, bool $bare): ?string
    {
        if (!$this->visible($node)) {
            if ($this->log->tracking) {
                $this->inline->profile?->reportSilentComments($node, $this->log);
            }

            return null;
        }
        $image = $node->role === ParagraphRole::Image ? $this->figures->blockImage($node) : null;
        if ($image !== null) {
            return $this->pad($depth) . $this->figures->imageParagraph($image, $node);
        }
        $content = ($this->inline->snippetNodes ? $this->inline->snippets?->copyContent($node) : null)
            ?? $this->inline->inlines($node->children);
        if ($content === '' && $this->inline->profile !== null) {
            // C2-H-019: a paragraph a profile has emptied writes nothing, which the engine decides beside its siblings.
            return $node === $this->documentParagraph ? null : throw new UnsupportedNode();
        }
        $carriers = $this->copyCarriers($node);
        if ($node->attrs === null && $node->lang === null && $node->dir === null && $carriers === '' && ($bare || !$this->lines)) {
            return $bare ? $this->pad($depth) . $content : $this->pad($depth) . '<p>' . $content . '</p>';
        }

        return $this->pad($depth) . '<p' . $this->paragraphAttrs($node, $carriers) . '>' . $content . '</p>';
    }

    /**
     * C2-H-215: the roundtrip carriers of a copy paragraph, or ''.
     */
    public function copyCarriers(Paragraph $node): string
    {
        if (!$this->o->roundtrip) {
            return '';
        }
        if ($this->inline->copyCarriers !== null) {
            return $this->inline->copyCarriers->of($node);
        }

        return $this->inline->snippetNodes ? $this->inline->snippets?->paragraphCarriers($node) ?? '' : '';
    }

    /**
     * C2-H-016, C2-H-215: the attributes of a paragraph; the source line stands after the snippet carriers too.
     */
    public function paragraphAttrs(Paragraph $node, string $carriers = ''): string
    {
        $line = $this->line($node->pos);
        $previous = $this->log->currentTyped;
        $this->log->currentTyped = $node;
        $attrs = $this->attrs($node->attrs, $node->lang, $node->dir, style: ['align' => true], line: $line);
        $this->log->currentTyped = $previous;
        $tail = $line === null ? '' : ' data-source-line="' . $line . '"';
        if ($carriers === '' || $tail === '' || !str_ends_with($attrs, $tail)) {
            return $attrs . $carriers;
        }

        return substr($attrs, 0, -strlen($tail)) . $carriers . $tail;
    }

    public function bareReadsBack(Paragraph|IncludeNode $node, ?BlockContent $next = null): bool
    {
        return $this->figures->bareReadsBack($node, $next);
    }

    /**
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function holdSilent(TypedProfile $profile, BlockContent $node, bool $comments = false): void
    {
        $pos = property_exists($node, 'pos') ? $node->pos : null;
        if (!$pos instanceof Position) {
            throw new UnsupportedNode();
        }
        $count = $this->log->count();
        $this->log->holding = true;
        if ($comments && $node instanceof Paragraph) {
            $profile->reportSilentComments($node, $this->log);
        } else {
            $profile->reportSilent($node, $this->log);
        }
        $this->log->holding = false;
        $this->log->holdTyped($count, $pos);
    }

    /**
     * C2-H-050, C2-H-053: raw HTML is written as it is under `rawHtml`, and escaped in a code block otherwise. A raw
     * block of another format writes nothing and is reported.
     */
    private function rawBlock(RawBlock $node, int $depth): ?string
    {
        if ($node->format !== 'html') {
            if ($this->log->tracking) {
                $this->log->loss('raw-format-dropped', 'warning', ['kind' => 'block', 'format' => $node->format, 'target' => 'HTML']);
            }

            return null;
        }
        if ($this->o->rawHtml) {
            $html = str_ends_with($node->value, "\n") ? substr($node->value, 0, -1) : $node->value;

            return $this->o->opaque?->hide($html, $this->isFragment) ?? $html;
        }
        $this->log->escapedRaw = true;

        return $this->pad($depth) . '<pre' . $this->attrs($node->attrs, $node->lang, $node->dir, line: $this->line($node->pos))
            . '><code class="language-html">'
            . Escape::text($node->value) . '</code></pre>';
    }

    private function thematicBreak(ThematicBreak $node, int $depth): string
    {
        $attrs = $this->attrs($node->attrs, $node->lang, $node->dir, line: $this->line($node->pos));

        return $this->pad($depth) . '<hr' . $attrs . ($this->o->xhtml ? ' />' : '>');
    }

    /**
     * C2-H-047, C2-H-048.
     */
    private function codeBlock(CodeBlock $node, int $depth): string
    {
        return $this->pad($depth) . $this->code($node, $this->inline->attrsOf($node->attrs));
    }

    /**
     * C2-H-206, C2-H-207: the `<pre>` of a code block, or the trusted HTML the `codeBlockRenderer` gives for it.
     */
    public function code(CodeBlock $node, ?Attrs $attrs): string
    {
        return $this->codeBlocks->code($node, $attrs);
    }

    /**
     * Numbers the notes of the whole document now: marks in text written as plain text (a title, an include caption)
     * still number their notes (RenderState scans the whole tree).
     */
    public function scanNotes(): void
    {
        $this->inline->notes();
    }

    /**
     * C2-H-021: a heading above level 6 is a `div` with the heading role and its level.
     */
    private function deepHeading(Heading $node, int $level, int $depth, bool $inSection): string
    {
        $id = $node->attrs->id ?? $this->headingIds->generated($node);
        $id = $inSection ? '' : ($id === '' ? null : $id ?? '');
        $attrs = $this->aw->build(
            $this->carriers->deepHeading($node, $level, $inSection),
            $id,
            $this->inline->attrsOf($node->attrs),
            $node->lang,
            style: ['align' => true],
            sourceLine: $this->line($node->pos),
            dir: $node->dir?->value,
        );

        return $this->pad($depth) . '<div' . $attrs . '>' . $this->inline->inlines($node->children) . '</div>';
    }

    /**
     * Whether a loss sends the render to the engine path.
     */
    public function log(): RenderLog
    {
        return $this->log;
    }

    public function strict(): bool
    {
        return $this->strict;
    }

    /**
     * C2-N-079: under `roundtrip` each expanded include that no expanded include holds is reported, as it reads back as
     * its blocks; the walk follows `HtmlRenderer::roundtripIncludes()`, child lists only.
     */
    private function roundtripIncludes(Document $doc): void
    {
        $stack = array_reverse($doc->children);
        while ($stack !== []) {
            $node = array_pop($stack);
            // A block the profile degrades writes its text, which holds no include.
            if ($this->inline->profile?->degrades($node) === true) {
                continue;
            }
            if ($node instanceof IncludeNode && $node->children !== null) {
                $this->log->loss(
                    'include-expanded-roundtrip',
                    'warning',
                    ['path' => (new TypedIncludeText())->shownPath($node)],
                    $node->pos?->file,
                    at: $node,
                );

                continue;
            }
            $children = get_object_vars($node)['children'] ?? null;
            if ($node instanceof BlockExtension && $children === []) {
                $children = $node->fallback;
            }
            foreach (is_array($children) ? array_reverse($children) : [] as $child) {
                if ($child instanceof Node) {
                    $stack[] = $child;
                }
            }
        }
    }

    public function table(Table $table, int $depth): string
    {
        return $this->tables->table($table, $depth);
    }

    /**
     * C2-N-074: the caption of an unexpanded include, under any profile.
     *
     * @return array<string>
     */
    public function degradedCaption(?Caption $caption, int $depth): array
    {
        if ($caption === null) {
            return [];
        }
        $degrade = $this->degrade
            ?? new TypedDegrade($this, new TypedProfile($this->o->profile), $this->inline->plain, "<br>\n", $this->inline);

        return $degrade->caption($caption, $depth);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    public function plainOf(array $nodes): string
    {
        $this->glyphs ??= new TypedPlainText(false, $this->o->smartTypography ? $this->o->quotes : null);

        return $this->glyphs->of($nodes);
    }
}
