<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Include\Expander;
use MarkupCarve\Carve\Json\TypedNodeMap;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Snippet\Placement;

/**
 * HTML rendering methods for the mutable tree.
 *
 * @internal
 */
trait BlockHtml
{
    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param int $depth
     *
     * @return array<string>
     */
    public function blocks(array $nodes, int $depth): array
    {
        $out = [];
        foreach ($this->documentBlocks($nodes) as $node) {
            $html = $this->block($node, $depth);
            if ($html !== null) {
                $out[] = $html;
            }
        }

        return $out;
    }

    /**
     * Whether a block writes anything at its place.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return bool
     */
    public static function visible(Node $node): bool
    {
        if (isset(self::SILENT[$node->type])) {
            return false;
        }

        return $node->type !== 'paragraph' || !self::onlyComments($node->children ?? []);
    }

    /**
     * C2-H-019: only comments, once the breaks that C2-H-069 does not write are left out.
     *
     * @param array<\MarkupCarve\Carve\Node> $kids
     *
     * @return bool
     */
    private static function onlyComments(array $kids): bool
    {
        $hard = false;
        foreach ($kids as $kid) {
            if ($kid->type === 'hard_break') {
                $hard = true;
            } elseif ($kid->type !== 'comment' && $kid->type !== 'soft_break') {
                return false;
            }
        }
        if (!$hard) {
            return true;
        }
        foreach (InlineRenderer::dropCommentLineBreaks($kids) as $kid) {
            if ($kid->type !== 'comment') {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-H-019: an uncaptioned paragraph whose content writes nothing once the profile has degraded it. A break
     * counts as written unless a comment line takes it (C2-H-069). It is rendered once here so that what it
     * reports is reported, and skipped after that.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return bool
     */
    private function silent(Node $node): bool
    {
        if (isset($this->state->silenced[$node])) {
            return true;
        }
        if (!$this->emptyAfterProfile($node)) {
            return false;
        }
        $this->block($node, 0);
        $this->state->silenced[$node] = true;

        return true;
    }

    private function emptyAfterProfile(Node $node): bool
    {
        if ($this->profile === null || $node->kind !== NodeType::Paragraph || isset($node->f['caption'])) {
            return false;
        }
        $kids = $node->children ?? [];
        $empty = false;
        foreach (InlineRenderer::dropCommentLineBreaks($kids, false, $this->profile) as $kid) {
            if ($this->inline->writesNothing($kid)) {
                $empty = true;
            } elseif ($kid->kind !== NodeType::Comment) {
                return false;
            }
        }

        return $empty;
    }

    /**
     * Reports a node that writes nothing at its place once, however often its container is walked.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param bool $defer
     *
     * @return void
     */
    private function reportSilent(Node $node, bool $defer = false): void
    {
        if ($this->profile === null || isset($this->state->silenced[$node])) {
            return;
        }
        $this->state->silenced[$node] = true;
        $previous = $this->log->currentNode;
        $this->log->currentNode = $node;
        $count = $this->log->count();
        $this->log->holding = $defer;
        $this->profile->reportSilent($node);
        $this->log->holding = false;
        $this->log->currentNode = $previous;
        if ($defer) {
            $this->log->hold($count, $node);
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    public function visibleOf(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (!self::visible($node)) {
                // Found ahead of the siblings before it; the log holds the report until a later node reports.
                $this->reportSilent($node, true);
            } elseif (!$this->silent($node)) {
                $out[] = $node;
            }
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     * @param \MarkupCarve\Carve\Html\QuoteBody|null $quote
     *
     * @return string|null Null when the block renders nothing.
     */
    public function block(Node $node, int $depth, ?QuoteBody $quote = null): ?string
    {
        $previous = $this->log->currentNode;
        $this->log->currentNode = $node;
        try {
            if ($quote !== null && $node->kind === NodeType::Paragraph) {
                return $this->paragraphBlock($node, $depth, $quote);
            }

            return $this->blockContent($node, $depth);
        } finally {
            $this->log->currentNode = $previous;
        }
    }

    private function blockContent(Node $node, int $depth): ?string
    {
        if (isset($this->state->silenced[$node])) {
            return null;
        }
        if ($this->profile !== null && !self::visible($node)) {
            $this->reportSilent($node);

            return null;
        }
        if ($this->profile !== null && !$this->profile->allowsBlock($node, $depth)) {
            // C2-N-077: a degraded include is reported once, as degraded, and not as unresolved.
            return $this->profile->degradeBlock($node, $depth);
        }
        if (isset(self::SILENT[$node->type])) {
            return null;
        }
        if (self::hasFigureCaption($node)) {
            return $this->captionedBlock($node, $depth, false);
        }
        // An invisible paragraph is caught by paragraph(); the walk of visible() runs once.
        $method = self::BLOCKS[$node->type] ?? 'genericBlock';

        return $this->$method($node, $depth);
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     * @param \MarkupCarve\Carve\Html\QuoteBody|null $quote
     *
     * @return string|null
     */
    private function paragraphBlock(Node $node, int $depth, ?QuoteBody $quote = null): ?string
    {
        $from = count($this->state->descriptions);
        $html = $this->paragraph($node, $depth, false);
        if ($from === count($this->state->descriptions)) {
            return $html;
        }
        if ($quote !== null) {
            $quote->describe($depth, fn (int $at): ?string => $this->withLongDescriptions(null, $from, $at));

            return $html;
        }

        return $this->withLongDescriptions($html, $from, $depth);
    }

    /**
     * C2-H-218: a leaf extension no handler claimed is a div of its name around its label.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function leafExtension(Node $node, int $depth): string
    {
        $name = PlainText::str($node->f['name'] ?? '');

        return $this->state->pad($depth) . '<div' . $this->attrs($node, ['ext-' . $name]) . '>'
            . $this->inline->leaf($node->children ?? [], $depth + 1) . '</div>';
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function headingBlock(Node $node, int $depth): string
    {
        return $this->heading($node, $depth, false);
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function thematicBreak(Node $node, int $depth): string
    {
        return $this->state->pad($depth) . '<hr' . $this->attrs($node) . ($this->o->xhtml ? ' />' : '>');
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return string
     */
    private function codeBlockAt(Node $node, int $depth): string
    {
        $html = $this->codeBlock($node);
        if ($this->o->codeBlockRenderer !== null) {
            // C2-H-206, C2-H-207: trusted host HTML in place of the default, or null to keep it.
            $host = ($this->o->codeBlockRenderer)($node, $html, new TypedNodeMap($this->sourceTexts()));
            if ($host !== null && !is_string($host)) {
                throw new CarveOptionError('codeBlockRenderer', 'returned a value that is neither text nor nothing');
            }
            $html = $host ?? $html;
        }

        return $this->state->pad($depth) . $html;
    }

    /**
     * C2-H-133: an unexpanded include without a caption is laid out as a paragraph at its place.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return bool
     */
    public static function paragraphLike(Node $node): bool
    {
        return $node->type === 'paragraph'
            || ($node->type === 'include' && $node->children === null && !(($node->caption()) instanceof Node));
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     * @param bool $bare
     *
     * @return string
     */
    private function unexpandedInclude(Node $node, int $depth, bool $bare): string
    {
        $this->log->loss('include-unresolved', 'warning', ['path' => Expander::shownPath($node)], $node->file, node: $node);
        $text = Escape::text(self::includeText($node));
        if ($bare) {
            return $this->state->pad($depth) . $text;
        }
        // C2-H-016: the paragraph of an unexpanded include is the element of a block node.
        $line = $this->line($node);

        return $this->state->pad($depth) . ($line === null ? '<p>' : '<p data-source-line="' . $line . '">') . $text . '</p>';
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return bool
     */
    private static function hasFigureCaption(Node $node): bool
    {
        return in_array($node->type, ['paragraph', 'code_block', 'block_quote'], true)
            && ($node->caption()) instanceof Node;
    }

    /**
     * C2-H-062, C2-H-063: the figure is an HTML element, not a tree node.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     * @param bool $panel
     *
     * @return string
     */
    private function captionedBlock(Node $node, int $depth, bool $panel): string
    {
        $inner = clone $node;
        unset($inner->f['caption'], $inner->f['attrs'], $inner->f['lang'], $inner->f['dir']);
        if ($inner->ownStart >= 0) {
            $inner->start = $inner->ownStart;
        }
        $figure = $node;
        $attrs = $node->attrs();
        if ($node->type === 'code_block' && $attrs instanceof Attrs) {
            [$outer, $line] = LineOptions::split($attrs);
            if ($line !== null) {
                $inner->f['attrs'] = $line;
                $figure = clone $node;
                $figure->f['attrs'] = $outer;
                $figure->layout[Placement::STANDS_FOR] ??= $node;
            }
        }
        $children = $this->blocks([$inner], $depth + 1);
        $caption = $node->f['caption'];
        assert($caption instanceof Node);
        $children[] = $this->caption('figcaption', $caption, $depth + 1);

        return $this->container(
            '<figure' . $this->attrs($figure, $panel ? ['carve-figure-panel'] : []) . '>',
            '</figure>',
            $children,
            $depth,
        );
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function tableBlock(Node $node, int $depth): string
    {
        return $this->tables->table($node, $depth);
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function includeBlock(Node $node, int $depth): string
    {
        if ($node->children !== null) {
            return implode("\n", $this->blocks($node->children, $depth));
        }
        $html = $this->unexpandedInclude($node, $depth, false);
        $caption = $node->caption();
        // C2-N-074: the caption is written as C2-H-165 writes the caption of a degraded block.
        foreach ($caption instanceof Node ? $this->degradedCaption($caption) : [] as $text) {
            $html .= $text === '' ? '' : "\n" . $this->state->pad($depth) . '<p>' . $text . '</p>';
        }

        return $html;
    }

    /**
     * @return array<string>
     */
    private function degradedCaption(Node $caption): array
    {
        $profile = $this->profile;
        if ($profile === null) {
            $profile = new Profile(RenderProfile::Full, $this->log, $this->o);
            $profile->renderState = $this->state;
        }

        return $profile->captionList($caption);
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function sectionBlock(Node $node, int $depth): string
    {
        return $this->container(
            '<section' . $this->attrs($node) . '>',
            '</section>',
            $this->blocks($node->children ?? [], $depth + 1),
            $depth,
        );
    }

    /**
     * An unknown block type is written as a div of its blocks.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param int $depth
     *
     * @return string
     */
    private function genericBlock(Node $node, int $depth): string
    {
        return $this->container('<div' . $this->attrs($node) . '>', '</div>', $this->blocks($node->children ?? [], $depth + 1), $depth);
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param array<string> $base
     * @param array<string> $tail
     * @param array<array{0: string, 1: string|null}> $structural
     * @param array<array{0: string, 1: string|null}> $generated
     * @param array{decl?: string, first?: bool, align?: bool} $style
     * @param bool $block The element is a block element and takes `data-source-line` (C2-H-016).
     * @param string|null $element
     *
     * @return string
     */
    public function attrs(
        Node $node,
        array $base = [],
        array $tail = [],
        array $structural = [],
        array $generated = [],
        array $style = [],
        bool $block = true,
        ?string $element = null,
    ): string {
        $attrs = $node->attrs();
        $lang = $node->f['lang'] ?? null;
        if (
            $attrs === null && $lang === null && !isset($node->f['dir']) && $structural === [] && $base === [] && $tail === []
            && $generated === []
            && ($this->state->sourceLines === null || !$block) && !isset($style['decl'])
        ) {
            return '';
        }

        // A loss names the item, row or paragraph that holds the attribute, not the block being written.
        $previous = $this->log->currentNode;
        $this->log->currentNode = $node;
        $html = $this->aw->build(
            $structural,
            null,
            $attrs instanceof Attrs ? $attrs : null,
            is_string($lang) ? $lang : null,
            $base,
            $tail,
            $generated,
            $style,
            $block ? $this->line($node) : null,
            AttrWriter::dirOf($node),
            $element,
        );
        $this->log->currentNode = $previous;

        return $html;
    }

    /**
     * C2-H-005, C2-H-008: child blocks one level in, an empty body as one empty line.
     *
     * @param string $open
     * @param string $close
     * @param array<string> $children
     * @param int $depth
     *
     * @return string
     */
    public function container(string $open, string $close, array $children, int $depth): string
    {
        $pad = $this->state->pad($depth);
        if ($children === []) {
            return $pad . $open . "\n\n" . $pad . $close;
        }

        return $pad . $open . "\n" . implode("\n", $children) . "\n" . $pad . $close;
    }
}
