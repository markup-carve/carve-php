<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Snippet\Syntax;

/**
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
trait BlocksRules2
{
    /**
     * The kinds `leafBlock()` writes.
     *
     * @var array<string, true>
     */
    private const LEAF_KINDS = [
        NodeType::Paragraph->value => true,
        NodeType::Heading->value => true,
        NodeType::ThematicBreak->value => true,
        NodeType::CodeBlock->value => true,
        NodeType::RawBlock->value => true,
        NodeType::Comment->value => true,
        NodeType::Frontmatter->value => true,
        NodeType::IncludeNode->value => true,
        NodeType::LinkReferenceDefinition->value => true,
        NodeType::AbbreviationDef->value => true,
        NodeType::SnippetDefinition->value => true,
        NodeType::SnippetUse->value => true,
        NodeType::DefinitionTerm->value => true,
        NodeType::Table->value => true,
    ];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_PARAGRAPH_HEADING_DEFINITION_TERM_TABLE = [
        NodeType::Paragraph,
        NodeType::Heading,
        NodeType::DefinitionTerm,
        NodeType::Table,
    ];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_BLOCK_QUOTE_DIV_AND_4 = [
        NodeType::BlockQuote,
        NodeType::Div,
        NodeType::Admonition,
        NodeType::Directive,
        NodeType::FigureGroup,
        NodeType::LineBlock,
    ];

    /**
     * Whether the paragraph `node` starts with an em dash node of source `---` and a format name (C2-B-232).
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     *
     * @return bool
     */
    private function opensWithTypedLead(Node|array $node): bool
    {
        $read = $this->w->read;
        $children = $read->childList($node);
        $first = $children[0] ?? null;
        $next = $children[1] ?? null;
        if (
            !$read->is($first, NodeType::SmartPunctuation) || $read->source($first) !== '---'
            || !$read->is($next, NodeType::Text)
        ) {
            return false;
        }
        $line = '---' . $read->value($next);
        $line = substr($line, 0, strcspn($line, "\n"));

        return LineShapes::typedFrontmatter($line, 0, strlen($line)) !== null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $before
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $after
     */
    private function adjacentOrdered(Node|array $before, Node|array $after): bool
    {
        $read = $this->w->read;

        return $read->markerKind($before) === 'ordered' && $read->markerKind($after) === 'ordered'
            && $read->markerDelimiter($before) === $read->markerDelimiter($after);
    }

    /**
     * C2-W-059: the blank lines before the comment `node`, which follows `before`.
     *
     * @param array<mixed> $before
     * @param array<mixed> $node
     * @param string $path
     *
     * @return int
     */
    private function blankLinesBeforeComment(\MarkupCarve\Carve\Ast\Node|array $before, \MarkupCarve\Carve\Ast\Node|array $node, string $path): int
    {
        if ($this->isReadIntoContainer($before, $node)) {
            $this->w->lose($path, 'comment', null);
        }

        return $this->commentBlankLines($before, $node, isset($this->w->openFences[$path]));
    }

    /**
     * C2-B-138: whether the comment `node` below `before` is read into the open container above, so it is lost.
     *
     * @param array<mixed> $before
     * @param array<mixed> $node
     *
     * @return bool
     */
    private function isReadIntoContainer(\MarkupCarve\Carve\Ast\Node|array $before, \MarkupCarve\Carve\Ast\Node|array $node): bool
    {
        if (!$this->isCommentLine($node) || $this->isRegionMarker($node)) {
            return false;
        }
        if ($this->isOpenContainer($before)) {
            // C2-W-123 writes the final fence open when a comment follows it.
            return $this->lastFence($before) === null;
        }

        // So is every later comment line of the run.
        return $this->isCommentLine($before) && $this->reaching !== null && $this->isOpenContainer($this->reaching);
    }

    /**
     * C2-W-059: the blank lines before the comment `node`, which follows `before`, without reporting anything.
     *
     * @param array<mixed> $before
     * @param array<mixed> $node
     * @param bool $openFence Whether `node` is a fence written open (C2-W-123).
     *
     * @return int
     */
    private function commentBlankLines(\MarkupCarve\Carve\Ast\Node|array $before, \MarkupCarve\Carve\Ast\Node|array $node, bool $openFence = false): int
    {
        $read = $this->w->read;
        if ($read->is($before, NodeType::CodeBlock) && $this->hasCaption($before) && $read->form($node) === 'line') {
            return 0;
        }
        if ($this->isCommentLine($node) && $this->isOpenContainer($before)) {
            if ($this->isRegionMarker($node)) {
                // A region marker closes the container, so it follows a closed block directly, as at top level; a fence
                // the container ends with keeps its closer and one blank line (C2-W-034, C2-W-123).
                return $this->takesLineBelow($before) || $this->lastFence($before) !== null ? 1 : 0;
            }

            // C2-B-138: an ordinary comment line stays in the open container, unless it ends its final fence.
            return $this->lastFence($before) !== null ? 0 : 1;
        }

        return $this->takesLineBelow($before) || $openFence ? 1 : 0;
    }

    /**
     * Whether a comment-only line directly below `node` would be read into it (C2-B-024, C2-A-086).
     *
     * @param array<mixed> $node
     *
     * @return bool
     */
    private function takesLineBelow(\MarkupCarve\Carve\Ast\Node|array $node): bool
    {
        $read = $this->w->read;
        $type = $read->kind($node);
        if (in_array($type, self::KINDS_PARAGRAPH_HEADING_DEFINITION_TERM_TABLE, true) || $this->hasCaption($node)) {
            return true;
        }
        if (!in_array($type, self::LAZY, true)) {
            return false;
        }
        if ($type === NodeType::BlockQuote) {
            return true;
        }
        $children = $read->childList($node);
        $last = end($children);

        return ($last instanceof \MarkupCarve\Carve\Ast\Node || is_array($last)) && $this->takesLineBelow($last);
    }

    /**
     * Whether a caption has content that can produce a caption line.
     *
     * @param array<mixed> $node
     *
     * @return bool
     */
    private function hasCaption(\MarkupCarve\Carve\Ast\Node|array $node): bool
    {
        $caption = $this->writtenCaption($node);

        return $caption !== null && $this->w->read->childList($caption) !== [];
    }

    /**
     * @param array<mixed> $node
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null
     */
    private function writtenCaption(\MarkupCarve\Carve\Ast\Node|array $node): Node|array|null
    {
        $read = $this->w->read;
        $caption = $read->node($node, 'caption');
        if ($caption !== null) {
            return $caption;
        }
        $fallback = $read->nodes($node, 'fallback');
        if (
            !$read->is($node, NodeType::BlockExtension) || $read->sourceForm($node) !== 'fence'
            || $fallback === null || count($fallback) !== 1
            || (!$fallback[0] instanceof \MarkupCarve\Carve\Ast\Node && !is_array($fallback[0]))
            || !$read->is($fallback[0], NodeType::CodeBlock)
        ) {
            return null;
        }

        return $read->node($fallback[0], 'caption');
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     *
     * @return bool
     */
    private function isOpenContainer(Node|array $node): bool
    {
        return $this->w->read->isAny($node, self::OPEN);
    }

    /**
     * A final fence below this container can stay open before a following comment (C2-W-123).
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     */
    private function holdsTerminalFence(Node|array $node): bool
    {
        return $this->isOpenContainer($node)
            || $this->w->read->isAny($node, self::KINDS_BLOCK_QUOTE_DIV_AND_4);
    }

    /**
     * The fence that ends the open container `node`, or null.
     *
     * @param array<mixed> $node
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<mixed>|null
     */
    private function lastFence(\MarkupCarve\Carve\Ast\Node|array $node): \MarkupCarve\Carve\Ast\Node|array|null
    {
        $read = $this->w->read;
        $at = $node;
        while ($this->holdsTerminalFence($at)) {
            $children = $read->childList($at);
            $last = end($children);
            if (!$last instanceof \MarkupCarve\Carve\Ast\Node && !is_array($last)) {
                return null;
            }
            $at = $last;
        }
        $type = $read->kind($at);

        return $type === NodeType::CodeBlock || $type === NodeType::RawBlock || ($type === NodeType::Comment
            && $read->form($at) === 'block') ? $at : null;
    }

    /**
     * C2-W-123: the fence an open container ends with is written open where a comment line follows the container.
     *
     * @param array<mixed> $node
     * @param string $path
     * @param array<mixed>|null $next
     *
     * @return void
     */
    private function markFenceBeforeComment(\MarkupCarve\Carve\Ast\Node|array $node, string $path, \MarkupCarve\Carve\Ast\Node|array|null $next): void
    {
        if (
            $next === null || !$this->isCommentLine($next) || $this->isRegionMarker($next) || !$this->isOpenContainer($node)
            || $this->lastFence($node) === null
        ) {
            return;
        }
        $at = $node;
        while ($this->holdsTerminalFence($at)) {
            if ($this->hasColonRun($at, $path)) {
                $this->w->openFences[$path] = true;
            }
            $children = $this->w->read->childList($at);
            $path .= '/children/' . (count($children) - 1);
            $last = end($children);
            if (!$last instanceof \MarkupCarve\Carve\Ast\Node && !is_array($last)) {
                return;
            }
            $at = $last;
        }
        $this->w->openFences[$path] = true;
    }

    /**
     * The attribute line of `node` written above a comment (C2-W-122, C2-W-129, C2-W-130).
     *
     * @param array<mixed> $node
     * @param string $path
     *
     * @return string
     */
    private function followingAttributes(\MarkupCarve\Carve\Ast\Node|array $node, string $path): string
    {
        $type = $this->w->read->kind($node);
        if ($type === NodeType::ListNode) {
            return $this->listAttributes($node, $this->lists()->markers($node, $path)[1]);
        }
        if ($type === NodeType::Div) {
            $classes = $this->w->read->classes($node);
            if ($this->usesHardBreakOpener($node, $path)) {
                return BraceBlock::of($node, ['skipClasses' => [count($classes) - 1]]);
            }
            $name = $this->divName($node);
            $block = BraceBlock::of($node, $name === null ? [] : ['skipClasses' => [0]]);

            return $block === '' && $name !== null ? BraceBlock::of($node) : $block;
        }
        if ($type === NodeType::Table) {
            $line = $this->tables()->attributeLine($node, $path);

            return $line !== '' ? $line : '{footer-rows=0}';
        }

        return BraceBlock::of($node);
    }

    /**
     * C2-W-018: whether `node`, the second block of a tight item, is a nested list directly below the first paragraph.
     *
     * @param array<mixed> $before
     * @param array<mixed> $node
     * @param int $at
     * @param string $path
     *
     * @return bool
     */
    private function isNestedList(\MarkupCarve\Carve\Ast\Node|array $before, \MarkupCarve\Carve\Ast\Node|array $node, int $at, string $path): bool
    {
        $read = $this->w->read;
        if ($at !== 1 || !$read->is($node, NodeType::ListNode) || !$read->is($before, NodeType::Paragraph)) {
            return false;
        }
        // C2-W-126, C2-B-015: only a bullet or a first marker with the value 1 opens a list below a paragraph.
        if (($read->markerKind($node) ?? '') === 'ordered' && ($read->markerStart($node) ?? 1) !== 1) {
            return false;
        }

        return $this->listAttributes($node, $this->lists()->markers($node, $path . '/' . $at)[1]) === '';
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    public function block(\MarkupCarve\Carve\Ast\Node|array $node, string $path, string $prefix): void
    {
        $type = $this->w->read->kind($node);
        $this->w->starts[] = [count($this->w->lines), $path, $type->value ?? ''];
        if ($type !== null && isset(self::LEAF_KINDS[$type->value])) {
            $this->leafBlock($type, $node, $path, $prefix);
        } else {
            $this->containerBlock($type, $node, $path, $prefix);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function leafBlock(NodeType $type, \MarkupCarve\Carve\Ast\Node|array $node, string $path, string $prefix): void
    {
        match ($type) {
            NodeType::Paragraph => $this->paragraph($node, $path, $prefix),
            NodeType::Heading => $this->heading($node, $path, $prefix),
            NodeType::ThematicBreak => $this->leafLine($node, $prefix, '***'),
            NodeType::CodeBlock, NodeType::RawBlock => $this->codeBlock($node, $path, $prefix, true),
            NodeType::Comment => $this->comment($node, $path, $prefix),
            NodeType::Frontmatter => $this->frontmatter($node, $path, $prefix),
            NodeType::IncludeNode => $this->includeBlock($node, $path, $prefix),
            NodeType::LinkReferenceDefinition => $this->linkDefinition($node, $path, $prefix),
            NodeType::AbbreviationDef => $this->abbreviationDefinition($node, $path, $prefix),
            NodeType::SnippetDefinition => $this->snippetDefinition($node, $path, $prefix),
            NodeType::SnippetUse => $this->snippetUseLine($node, $prefix),
            NodeType::DefinitionTerm => $this->textLeaf($node, $path, $prefix, ':: ', '   '),
            NodeType::Table => $this->table($node, $path, $prefix),
            default => null,
        };
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param string $prefix
     *
     * @return void
     */
    private function snippetUseLine(Node|array $node, string $prefix): void
    {
        $this->w->emit($prefix, Syntax::spelling($this->w->read->name($node) ?? ''));
    }

    /**
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function containerBlock(?NodeType $type, \MarkupCarve\Carve\Ast\Node|array $node, string $path, string $prefix): void
    {
        match ($type) {
            NodeType::Footnote => $this->footnote($node, $path, $prefix),
            NodeType::ListNode => $this->listBlock($node, $path, $prefix),
            NodeType::DefinitionList => $this->definitionList($node, $path, $prefix),
            NodeType::DefinitionDescription => $this->body($node, $path, $prefix, ': ', 2, false),
            NodeType::BlockQuote => $this->blockQuote($node, $path, $prefix),
            NodeType::Div => $this->div($node, $path, $prefix),
            NodeType::Admonition, NodeType::Directive => $this->namedDiv($node, $path, $prefix),
            NodeType::FigureGroup => $this->figureGroup($node, $path, $prefix),
            NodeType::LineBlock => $this->lineBlock($node, $path, $prefix),
            NodeType::BlockExtension => $this->blockExtension($node, $path, $prefix),
            NodeType::LeafExtension => $this->leafExtension($node, $path, $prefix),
            default => $this->childrenOnly($node, $path, $prefix),
        };
    }

    /**
     * C2-W-047: the attributes of a block, as one brace block on the line above it.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     * @param string $path
     * @param string $prefix
     * @param array{keys?: array<array{0: string, 1: string}>, skipClasses?: array<int>, skipKeys?: array<string>} $extra
     *
     * @return void
     */
    private function attributeLine(Node|array $node, string $path, string $prefix, array $extra = []): void
    {
        if ($this->w->prewritten === $path) {
            $this->w->prewritten = null;

            return;
        }
        $this->checkAttrs($node, $path);
        $block = BraceBlock::of($node, $extra);
        if ($block !== '') {
            $this->w->emit($prefix, $block);
        }
    }

    /**
     * C2-W-117: a class that holds a space, a tab or a line break has no spelling; neither has `dir`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     * @param string $path
     *
     * @return void
     */
    public function checkAttrs(Node|array $node, string $path): void
    {
        $read = $this->w->read;
        $type = Kinds::name($node);
        foreach ($read->classes($node) as $class) {
            if (strpbrk($class, " \t\n") !== false || $class === '') {
                $this->w->lose($path, $type, 'attrs');
            }
        }
        if ($read->has($node, 'dir')) {
            $this->w->lose($path, $type, 'dir');
        }
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function leafExtension(\MarkupCarve\Carve\Ast\Node|array $node, string $path, string $prefix): void
    {
        $this->checkAttrs($node, $path);
        $writer = new LeafExtension($this->w, $this->inline, fn (array $nodes): Context => $this->context($nodes, false, $prefix));
        $this->w->emit($prefix, $writer->line($node, $path));
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     * @param string $prefix
     * @param string $line
     *
     * @return void
     */
    private function leafLine(Node|array $node, string $prefix, string $line): void
    {
        $block = BraceBlock::of($node);
        if ($block !== '') {
            $this->w->emit($prefix, $block);
        }
        $this->w->emit($prefix, $line);
    }

    /**
     * A context for the content of a text leaf.
     *
     * @param array<mixed> $nodes
     * @param bool $lineStart
     * @param string $prefix
     *
     * @return \MarkupCarve\Carve\Writer\Context
     */
    private function context(array $nodes, bool $lineStart, string $prefix = ''): Context
    {
        $c = new Context();
        $c->bareBreaks = $this->bareBreaks;
        $c->counts = Inline::counts($nodes);
        $c->lineStart = $lineStart;
        $c->blockDepth = $this->blockDepth - 1;
        $c->untrackedDepth = $this->untrackedDepth;
        $c->hasFencedAncestor = $this->fencedAncestors > 0;
        $c->fenceRun = $this->fenceRun;
        $c->inQuote = str_contains($prefix, '>');
        $c->afterDescriptions = $this->w->afterDescriptions;
        $c->boxLead = $this->w->lead !== null && $this->w->lead === $this->w->boxLead;
        $c->owner = $prefix === '' && $this->blockDepth === 1 ? 'top'
            : (str_ends_with($prefix, '> ') || str_ends_with($prefix, '>') ? 'quote' : $this->bodyOwner);
        $c->writerState = $this->w;

        return $c;
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function paragraph(\MarkupCarve\Carve\Ast\Node|array $node, string $path, string $prefix): void
    {
        // C2-W-159: a paragraph whose only child is an inline use reads as a block use, so it is written as one.
        $read = $this->w->read;
        $children = $read->children($node);
        if (
            $children !== null && count($children) === 1 && is_array($children[0])
                && $read->is($children[0], NodeType::SnippetUse)
            && !$read->has($node, 'attrs') && !$read->has($node, 'caption')
        ) {
            $this->w->lose($path, 'paragraph', null);
            $this->snippetUseLine($children[0], $prefix);

            return;
        }
        $text = $this->textLeaf($node, $path, $prefix, '', '');
        $role = $read->string($node, 'role');
        if ($text !== null && $this->readRole($text, $node) !== $role) {
            $this->w->lose($path, 'paragraph', 'role', $role !== null);
        }
        $this->caption($read->node($node, 'caption'), $path . '/caption', $prefix);
    }

    /**
     * C2-W-154: the first line indented by one space; directly below a list, footnote or description that ends in a
     * closed block it stays at column 0. Below a footnote that ends in a block taking lazy lines it has no spelling.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     * @param string $path
     * @param string $text
     * @param bool $attributes
     *
     * @return string
     */
    private function metadataLeadText(Node|array $node, string $path, string $text, bool $attributes): string
    {
        $above = $this->above;
        if ($attributes || $above === null || !$this->isOpenContainer($above)) {
            return ' ' . $text;
        }
        // C2-W-154 needs the line directly below the container; across a comment line a blank line stands between.
        if ($above === $this->belowSibling && $this->directBelowContainer($above, $node, $path)) {
            return $text;
        }
        if (isset($this->spelledLeads[$path])) {
            return ' ' . $text;
        }
        // Below a blank line the indented line would be a block of the open container above (C2-B-026).
        $this->w->lose($path, 'paragraph', null);

        return ' ' . $text;
    }

    /**
     * C2-W-154: a top-level paragraph whose first line would read as a typed opener (C2-B-232) and starts with an em
     * dash node, which no backslash keeps, is written with that line indented by one space.
     *
     * @param array<mixed> $children
     * @param string $path
     * @param string $text
     *
     * @return bool
     */
    private function metadataLead(array $children, string $path, string $text): bool
    {
        $first = $children[0] ?? null;
        if (
            !is_array($first) || !$this->w->read->is($first, NodeType::SmartPunctuation)
            || $this->w->read->source($first) !== '---' || preg_match('#^/children/\d+$#', $path) !== 1
        ) {
            return false;
        }

        return LineShapes::typedFrontmatter($text, 0, strcspn($text, "\n")) !== null;
    }
}
