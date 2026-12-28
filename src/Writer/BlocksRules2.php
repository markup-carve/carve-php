<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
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
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return bool
     */
    private function opensWithTypedLead(Node $node): bool
    {
        $read = $this->w->read;
        $children = $read->childList($node);
        $first = $children[0] ?? null;
        if (!$first instanceof SmartPunctuation || $read->source($first) !== Shape::FRONT) {
            return false;
        }

        return $this->typedLeads[spl_object_id($node)] ??= $this->previewTypedLead($node);
    }

    /**
     * C2-W-154 depends on the first written line. A soft break ends the probe and a hard break
     * adds a backslash, which cannot end a format name.
     */
    private function previewTypedLead(Node $node): bool
    {
        $line = [];
        foreach ($this->w->read->childList($node) as $child) {
            $kind = $this->w->read->kind($child);
            if ($kind === NodeType::SoftBreak) {
                break;
            }
            if ($kind === NodeType::HardBreak) {
                return false;
            }
            $line[] = $child;
        }
        $name = $line[1] ?? null;
        if (count($line) === 2 && $name instanceof ReadonlyText && $name->attrs === null && $name->lang === null) {
            return $this->typedFirstLine(Shape::FRONT . $name->value);
        }
        // Keep losses local while resolving extension fallbacks and references as in this document.
        $state = new State($this->w->facts, false, $this->w->normalize);
        $state->extensions = $this->w->extensions;
        $state->labels = $this->w->labels;
        $state->abbreviations = $this->w->abbreviations;
        $preview = new Blocks($state);
        $preview->blockDepth = 1;
        $text = $preview->inline->content($line, '/children', $preview->context($line, true), -1);

        return $this->typedFirstLine($text);
    }

    private function typedFirstLine(string $text): bool
    {
        $end = strcspn($text, "\n");
        // The writer appends LF even to the last line. A final CR belongs to that line ending.
        if ($end > 0 && $text[$end - 1] === "\r") {
            $end--;
        }

        return LineShapes::typedFrontmatter($text, 0, $end) !== null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $before
     * @param \MarkupCarve\Carve\Ast\Node $after
     */
    private function adjacentOrdered(Node $before, Node $after): bool
    {
        $read = $this->w->read;

        return $read->markerKind($before) === 'ordered' && $read->markerKind($after) === 'ordered'
            && $read->markerDelimiter($before) === $read->markerDelimiter($after);
    }

    /**
     * C2-W-059: the blank lines before the comment `node`, which follows `before`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $before
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return int
     */
    private function blankLinesBeforeComment(Node $before, Node $node, string $path): int
    {
        if ($this->isReadIntoContainer($before, $node)) {
            $this->w->lose($path, 'comment', null);
        }

        return $this->commentBlankLines($before, $node, isset($this->w->openFences[$path]));
    }

    /**
     * C2-B-138: whether the comment `node` below `before` is read into the open container above, so it is lost.
     *
     * @param \MarkupCarve\Carve\Ast\Node $before
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return bool
     */
    private function isReadIntoContainer(Node $before, Node $node): bool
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
     * @param \MarkupCarve\Carve\Ast\Node $before
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param bool $openFence Whether `node` is a fence written open (C2-W-123).
     * @param string|null $beforePath Layout of the preceding block during indentation planning.
     *
     * @return int
     */
    private function commentBlankLines(
        Node $before,
        Node $node,
        bool $openFence = false,
        ?string $beforePath = null,
    ): int {
        $read = $this->w->read;
        if ($before instanceof CodeBlock && $this->hasCaption($before) && $read->form($node) === 'line') {
            return 0;
        }
        if ($this->isCommentLine($node) && $this->isOpenContainer($before)) {
            if ($this->isRegionMarker($node)) {
                // A region marker closes the container, so it follows a closed block directly, as at top level; a fence
                // the container ends with keeps its closer and one blank line (C2-W-034, C2-W-123).
                return $this->takesLineBelow($before, $beforePath) || $this->lastFence($before) !== null ? 1 : 0;
            }

            // C2-B-138: an ordinary comment line stays in the open container, unless it ends its final fence.
            return $this->lastFence($before) !== null ? 0 : 1;
        }

        return $this->takesLineBelow($before, $beforePath) || $openFence ? 1 : 0;
    }

    /**
     * Whether a comment-only line directly below `node` would be read into it (C2-B-024, C2-A-086).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string|null $path
     *
     * @return bool
     */
    private function takesLineBelow(Node $node, ?string $path = null): bool
    {
        $read = $this->w->read;
        $type = $read->kind($node);
        if (in_array($type, Position::COMMENT_BELOW_KINDS, true) || $this->hasCaption($node) || (new RawFence())->isText($node)) {
            return true;
        }
        if (!$this->isOpenContainer($node)) {
            return $type === NodeType::BlockQuote && !$this->fencedQuote($node, $path);
        }
        $children = $read->childList($node);
        $last = array_key_last($children);

        return $last !== null && $this->takesLineBelow(
            $children[$last],
            $path === null ? null : $path . '/children/' . $last,
        );
    }

    /**
     * Whether a caption has content that can produce a caption line.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return bool
     */
    private function hasCaption(Node $node): bool
    {
        $caption = $this->writtenCaption($node);

        return $caption !== null && $this->w->read->childList($caption) !== [];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return \MarkupCarve\Carve\Ast\Node|null
     */
    private function writtenCaption(Node $node): ?Node
    {
        $read = $this->w->read;
        $caption = $read->node($node, 'caption');
        if ($caption !== null) {
            return $caption;
        }
        $fallback = $read->nodes($node, 'fallback');
        if (
            !$node instanceof BlockExtension || $read->sourceForm($node) !== 'fence'
            || $fallback === null || count($fallback) !== 1
            || !$fallback[0] instanceof CodeBlock
        ) {
            return null;
        }

        return $read->node($fallback[0], 'caption');
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return bool
     */
    private function isOpenContainer(Node $node): bool
    {
        return in_array($node->type(), Position::OPEN_CONTAINER_KINDS, true);
    }

    /**
     * A final fence below this container can stay open before a following comment (C2-W-123).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function holdsTerminalFence(Node $node): bool
    {
        return $this->isOpenContainer($node)
            || $this->w->read->isAny($node, self::KINDS_BLOCK_QUOTE_DIV_AND_4);
    }

    /**
     * The fence that ends the open container `node`, or null.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return \MarkupCarve\Carve\Ast\Node|null
     */
    private function lastFence(Node $node): ?Node
    {
        $read = $this->w->read;
        $at = $node;
        while ($this->holdsTerminalFence($at)) {
            $children = $read->childList($at);
            $last = end($children);
            if (!$last instanceof Node) {
                return null;
            }
            $at = $last;
        }
        $type = $read->kind($at);
        if ((new RawFence())->isText($at)) {
            return null;
        }

        return $type === NodeType::CodeBlock || $type === NodeType::RawBlock || ($type === NodeType::Comment
            && $read->form($at) === 'block') ? $at : null;
    }

    private function needsOpenFence(Node $node, ?Node $next): bool
    {
        return $next !== null && $this->isCommentLine($next) && !$this->isRegionMarker($next)
            && $this->isOpenContainer($node) && $this->lastFence($node) !== null;
    }

    /**
     * C2-W-123: the fence an open container ends with is written open where a comment line follows the container.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Ast\Node|null $next
     *
     * @return void
     */
    private function markFenceBeforeComment(Node $node, string $path, ?Node $next): void
    {
        if (!$this->needsOpenFence($node, $next)) {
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
            if (!$last instanceof Node) {
                return;
            }
            $at = $last;
        }
        $this->w->openFences[$path] = true;
    }

    /**
     * The attribute line of `node` written above a comment (C2-W-122, C2-W-129, C2-W-130).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return string
     */
    private function followingAttributes(Node $node, string $path): string
    {
        $type = $this->w->read->kind($node);
        if ($type === NodeType::DefinitionTerm) {
            // C2-W-117: no attribute line stands between the entries of a description list.
            return '';
        }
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
     * @param \MarkupCarve\Carve\Ast\Node $before
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param int $at
     * @param string $path
     *
     * @return bool
     */
    private function isNestedList(Node $before, Node $node, int $at, string $path): bool
    {
        $read = $this->w->read;
        if ($at !== 1 || !$node instanceof ListNode || !$before instanceof Paragraph) {
            return false;
        }
        // C2-W-126, C2-B-015: only a bullet or a first marker with the value 1 opens a list below a paragraph.
        if (($read->markerKind($node) ?? '') === 'ordered' && ($read->markerStart($node) ?? 1) !== 1) {
            return false;
        }

        return $this->listAttributes($node, $this->lists()->markers($node, $path . '/' . $at)[1]) === '';
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    public function block(Node $node, string $path, string $prefix): void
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
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function leafBlock(NodeType $type, Node $node, string $path, string $prefix): void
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
            NodeType::DefinitionTerm => $this->textLeaf($node, $path, $prefix, Shape::TERM . ' ', '   '),
            NodeType::Table => $this->table($node, $path, $prefix),
            default => null,
        };
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $prefix
     *
     * @return void
     */
    private function snippetUseLine(Node $node, string $prefix): void
    {
        $this->w->emit($prefix, Syntax::spelling($this->w->read->name($node) ?? ''));
    }

    /**
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function containerBlock(?NodeType $type, Node $node, string $path, string $prefix): void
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
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     * @param array{keys?: array<array{0: string, 1: string}>, skipClasses?: array<int>, skipKeys?: array<string>} $extra
     *
     * @return void
     */
    private function attributeLine(Node $node, string $path, string $prefix, array $extra = []): void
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
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return void
     */
    public function checkAttrs(Node $node, string $path): void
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
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function leafExtension(Node $node, string $path, string $prefix): void
    {
        $this->checkAttrs($node, $path);
        $writer = new LeafExtension($this->w, $this->inline, fn (array $nodes): Context => $this->context($nodes, false, $prefix));
        $this->w->emit($prefix, $writer->line($node, $path));
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $prefix
     * @param string $line
     *
     * @return void
     */
    private function leafLine(Node $node, string $prefix, string $line): void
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
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param bool $lineStart
     * @param string $prefix
     *
     * @return \MarkupCarve\Carve\Writer\Context
     */
    private function context(array $nodes, bool $lineStart, string $prefix = ''): Context
    {
        $c = new Context();
        $c->bareBreaks = $this->bareBreaks;
        $c->hardLines = $this->hardLines;
        $c->counts = Inline::counts($nodes);
        $c->lineStart = $lineStart;
        $c->blockDepth = $this->blockDepth - 1;
        $c->untrackedDepth = $this->untrackedDepth;
        $c->hasFencedAncestor = $this->fencedAncestors > 0;
        $c->fenceRun = $this->fenceRun;
        $c->inQuote = str_contains($prefix, Shape::QUOTE);
        $c->indentedLines = $prefix !== '' && ($prefix[0] === ' ' || $prefix[0] === "\t");
        $c->afterDescriptions = $this->w->afterDescriptions;
        $c->boxLead = $this->w->lead !== null && $this->w->lead === $this->w->boxLead;
        $c->owner = $prefix === '' && $this->blockDepth === 1 ? 'top'
            : (str_ends_with($prefix, Shape::QUOTE . ' ') || str_ends_with($prefix, Shape::QUOTE) ? 'quote' : $this->bodyOwner);
        $c->writerState = $this->w;

        return $c;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function paragraph(Node $node, string $path, string $prefix): void
    {
        // C2-W-159: a paragraph whose only child is an inline use reads as a block use, so it is written as one.
        $read = $this->w->read;
        $children = $read->children($node);
        if (
            $children !== null && count($children) === 1
                && $children[0] instanceof SnippetUse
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
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $text
     * @param bool $attributes
     *
     * @return string
     */
    private function metadataLeadText(Node $node, string $path, string $text, bool $attributes): string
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
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $path
     * @param string $text
     *
     * @return bool
     */
    private function metadataLead(array $children, string $path, string $text): bool
    {
        $first = $children[0] ?? null;
        if (
            (!$first instanceof Node) || !$first instanceof SmartPunctuation
            || $this->w->read->source($first) !== Shape::FRONT || preg_match('#^/children/\d+$#', $path) !== 1
        ) {
            return false;
        }

        return $this->typedFirstLine($text);
    }
}
