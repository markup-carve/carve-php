<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Snippet\Syntax;

/**
 * @internal
 */
trait BlocksRules2
{
    /**
     * Whether the paragraph `node` starts with an em dash node of source `---` and a format name (C2-B-232).
     *
     * @param array<mixed> $node
     *
     * @return bool
     */
    private static function opensWithTypedLead(array $node): bool
    {
        $children = is_array($node['children'] ?? null) ? $node['children'] : [];
        $first = $children[0] ?? null;
        $next = $children[1] ?? null;
        if (
            !is_array($first) || ($first['type'] ?? null) !== 'smart_punctuation' || ($first['source'] ?? null) !== '---'
            || !is_array($next) || ($next['type'] ?? null) !== 'text'
        ) {
            return false;
        }
        $line = '---' . Inline::str($next, 'value');
        $line = substr($line, 0, strcspn($line, "\n"));

        return LineShapes::typedFrontmatter($line, 0, strlen($line)) !== null;
    }

    /**
     * @param array<mixed> $before
     * @param array<mixed> $after
     */
    private static function adjacentOrdered(array $before, array $after): bool
    {
        $left = is_array($before['marker'] ?? null) ? $before['marker'] : [];
        $right = is_array($after['marker'] ?? null) ? $after['marker'] : [];

        return ($left['kind'] ?? null) === 'ordered' && ($right['kind'] ?? null) === 'ordered'
            && ($left['delimiter'] ?? null) === ($right['delimiter'] ?? null);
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
    private function blankLinesBeforeComment(array $before, array $node, string $path): int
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
    private function isReadIntoContainer(array $before, array $node): bool
    {
        if (!self::isCommentLine($node) || self::isRegionMarker($node)) {
            return false;
        }
        if ($this->isOpenContainer($before)) {
            // C2-W-123 writes the final fence open when a comment follows it.
            return $this->lastFence($before) === null;
        }

        // So is every later comment line of the run.
        return self::isCommentLine($before) && $this->reaching !== null && $this->isOpenContainer($this->reaching);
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
    private function commentBlankLines(array $before, array $node, bool $openFence = false): int
    {
        if (($before['type'] ?? '') === 'code_block' && self::hasCaption($before) && ($node['form'] ?? '') === 'line') {
            return 0;
        }
        if (self::isCommentLine($node) && $this->isOpenContainer($before)) {
            if (self::isRegionMarker($node)) {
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
    private function takesLineBelow(array $node): bool
    {
        $type = $node['type'] ?? '';
        if (in_array($type, ['paragraph', 'heading', 'definition_term', 'table'], true) || self::hasCaption($node)) {
            return true;
        }
        if (!in_array($type, self::LAZY, true)) {
            return false;
        }
        if ($type === 'block_quote') {
            return true;
        }
        $children = is_array($node['children'] ?? null) ? $node['children'] : [];
        $last = end($children);

        return is_array($last) && $this->takesLineBelow($last);
    }

    /**
     * Whether a caption has content that can produce a caption line.
     *
     * @param array<mixed> $node
     *
     * @return bool
     */
    private static function hasCaption(array $node): bool
    {
        $caption = self::writtenCaption($node);

        return is_array($caption) && is_array($caption['children'] ?? null) && $caption['children'] !== [];
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<mixed>|null
     */
    private static function writtenCaption(array $node): ?array
    {
        if (is_array($node['caption'] ?? null)) {
            return $node['caption'];
        }
        $fallback = $node['fallback'] ?? null;
        $source = is_array($node['source'] ?? null) ? $node['source'] : [];
        if (
            ($node['type'] ?? null) !== 'block_extension' || ($source['form'] ?? null) !== 'fence'
            || !is_array($fallback) || count($fallback) !== 1 || !is_array($fallback[0] ?? null)
            || ($fallback[0]['type'] ?? null) !== 'code_block'
        ) {
            return null;
        }

        return is_array($fallback[0]['caption'] ?? null) ? $fallback[0]['caption'] : null;
    }

    /**
     * @param array<mixed> $node
     *
     * @return bool
     */
    private function isOpenContainer(array $node): bool
    {
        return in_array($node['type'] ?? '', self::OPEN, true);
    }

    /**
     * A final fence below this container can stay open before a following comment (C2-W-123).
     *
     * @param array<mixed> $node
     */
    private function holdsTerminalFence(array $node): bool
    {
        return $this->isOpenContainer($node)
            || in_array($node['type'] ?? '', ['block_quote', 'div', 'admonition', 'directive', 'figure_group', 'line_block'], true);
    }

    /**
     * The fence that ends the open container `node`, or null.
     *
     * @param array<mixed> $node
     *
     * @return array<mixed>|null
     */
    private function lastFence(array $node): ?array
    {
        $at = $node;
        while ($this->holdsTerminalFence($at)) {
            $children = is_array($at['children'] ?? null) ? $at['children'] : [];
            $last = end($children);
            if (!is_array($last)) {
                return null;
            }
            $at = $last;
        }
        $type = $at['type'] ?? '';

        return $type === 'code_block' || $type === 'raw_block' || ($type === 'comment' && ($at['form'] ?? '') === 'block') ? $at : null;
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
    private function markFenceBeforeComment(array $node, string $path, ?array $next): void
    {
        if (
            $next === null || !self::isCommentLine($next) || self::isRegionMarker($next) || !$this->isOpenContainer($node)
            || $this->lastFence($node) === null
        ) {
            return;
        }
        $at = $node;
        while ($this->holdsTerminalFence($at)) {
            if ($this->hasColonRun($at, $path)) {
                $this->w->openFences[$path] = true;
            }
            $children = is_array($at['children'] ?? null) ? $at['children'] : [];
            $path .= '/children/' . (count($children) - 1);
            $last = end($children);
            if (!is_array($last)) {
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
    private function followingAttributes(array $node, string $path): string
    {
        $type = $node['type'] ?? '';
        if ($type === 'list') {
            return $this->listAttributes($node, Lists::markers($node, $this->w, $path)[1]);
        }
        if ($type === 'div') {
            $classes = self::classes($node);
            if ($this->usesHardBreakOpener($node, $path)) {
                return BraceBlock::of($node, ['skipClasses' => [count($classes) - 1]]);
            }
            $name = $this->divName($node);
            $block = BraceBlock::of($node, $name === null ? [] : ['skipClasses' => [0]]);

            return $block === '' && $name !== null ? BraceBlock::of($node) : $block;
        }
        if ($type === 'table') {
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
    private function isNestedList(array $before, array $node, int $at, string $path): bool
    {
        if ($at !== 1 || ($node['type'] ?? '') !== 'list' || ($before['type'] ?? '') !== 'paragraph') {
            return false;
        }
        $marker = is_array($node['marker'] ?? null) ? $node['marker'] : [];
        // C2-W-126, C2-B-015: only a bullet or a first marker with the value 1 opens a list below a paragraph.
        if (($marker['kind'] ?? '') === 'ordered' && ($marker['start'] ?? 1) !== 1) {
            return false;
        }

        return $this->listAttributes($node, Lists::markers($node, $this->w, $path . '/' . $at)[1]) === '';
    }

    /**
     * @param array<mixed> $node
     *
     * @return array<string>
     */
    private static function classes(array $node): array
    {
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];

        return is_array($attrs['classes'] ?? null) ? array_values(array_filter($attrs['classes'], 'is_string')) : [];
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    public function block(array $node, string $path, string $prefix): void
    {
        $type = is_string($node['type'] ?? null) ? $node['type'] : '';
        $this->w->starts[] = [count($this->w->lines), $path, $type];
        if (!$this->leafBlock($type, $node, $path, $prefix)) {
            $this->containerBlock($type, $node, $path, $prefix);
        }
    }

    /**
     * @param string $type
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return bool
     */
    private function leafBlock(string $type, array $node, string $path, string $prefix): bool
    {
        match ($type) {
            'paragraph' => $this->paragraph($node, $path, $prefix),
            'heading' => $this->heading($node, $path, $prefix),
            'thematic_break' => $this->leafLine($node, $prefix, '***'),
            'code_block', 'raw_block' => $this->codeBlock($node, $path, $prefix, true),
            'comment' => $this->comment($node, $path, $prefix),
            'frontmatter' => $this->frontmatter($node, $path, $prefix),
            'include' => $this->includeBlock($node, $path, $prefix),
            'link_reference_definition' => $this->linkDefinition($node, $path, $prefix),
            'abbreviation_def' => $this->abbreviationDefinition($node, $path, $prefix),
            'snippet_definition' => $this->snippetDefinition($node, $path, $prefix),
            'snippet_use' => $this->w->emit($prefix, Syntax::spelling(Inline::str($node, 'name'))),
            'definition_term' => $this->textLeaf($node, $path, $prefix, ':: ', '   '),
            'table' => $this->table($node, $path, $prefix),
            default => null,
        };

        return in_array($type, [
            'paragraph', 'heading', 'thematic_break', 'code_block', 'raw_block', 'comment', 'frontmatter', 'include',
            'link_reference_definition', 'abbreviation_def', 'snippet_definition', 'snippet_use', 'definition_term', 'table',
        ], true);
    }

    /**
     * @param string $type
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function containerBlock(string $type, array $node, string $path, string $prefix): void
    {
        match ($type) {
            'footnote' => $this->footnote($node, $path, $prefix),
            'list' => $this->listBlock($node, $path, $prefix),
            'definition_list' => $this->definitionList($node, $path, $prefix),
            'definition_description' => $this->body($node, $path, $prefix, ': ', 2, false),
            'block_quote' => $this->blockQuote($node, $path, $prefix),
            'div' => $this->div($node, $path, $prefix),
            'admonition', 'directive' => $this->namedDiv($node, $path, $prefix),
            'figure_group' => $this->figureGroup($node, $path, $prefix),
            'line_block' => $this->lineBlock($node, $path, $prefix),
            'block_extension' => $this->blockExtension($node, $path, $prefix),
            'leaf_extension' => $this->leafExtension($node, $path, $prefix),
            default => $this->childrenOnly($node, $path, $prefix),
        };
    }

    /**
     * C2-W-047: the attributes of a block, as one brace block on the line above it.
     *
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     * @param array{keys?: array<array{0: string, 1: string}>, skipClasses?: array<int>, skipKeys?: array<string>} $extra
     *
     * @return void
     */
    private function attributeLine(array $node, string $path, string $prefix, array $extra = []): void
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
     * @param array<mixed> $node
     * @param string $path
     *
     * @return void
     */
    public function checkAttrs(array $node, string $path): void
    {
        foreach (self::classes($node) as $class) {
            if (strpbrk($class, " \t\n") !== false || $class === '') {
                $this->w->lose($path, Inline::str($node, 'type'), 'attrs');
            }
        }
        if (isset($node['dir'])) {
            $this->w->lose($path, Inline::str($node, 'type'), 'dir');
        }
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function leafExtension(array $node, string $path, string $prefix): void
    {
        $this->checkAttrs($node, $path);
        $writer = new LeafExtension($this->w, $this->inline, fn (array $nodes): Context => $this->context($nodes, false, $prefix));
        $this->w->emit($prefix, $writer->line($node, $path));
    }

    /**
     * @param array<mixed> $node
     * @param string $prefix
     * @param string $line
     *
     * @return void
     */
    private function leafLine(array $node, string $prefix, string $line): void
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
    private function paragraph(array $node, string $path, string $prefix): void
    {
        // C2-W-159: a paragraph whose only child is an inline use reads as a block use, so it is written as one.
        $children = $node['children'] ?? null;
        if (
            is_array($children) && count($children) === 1 && is_array($children[0]) && ($children[0]['type'] ?? null) === 'snippet_use'
            && !isset($node['attrs']) && !isset($node['caption'])
        ) {
            $this->w->lose($path, 'paragraph', null);
            $this->w->emit($prefix, Syntax::spelling(Inline::str($children[0], 'name')));

            return;
        }
        $text = $this->textLeaf($node, $path, $prefix, '', '');
        $role = is_string($node['role'] ?? null) ? $node['role'] : null;
        if ($text !== null && self::readRole($text, $node) !== $role) {
            $this->w->lose($path, 'paragraph', 'role', $role !== null);
        }
        $this->caption($node['caption'] ?? null, $path . '/caption', $prefix);
    }

    /**
     * C2-W-154: the first line indented by one space; directly below a list, footnote or description that ends in a
     * closed block it stays at column 0. Below a footnote that ends in a block taking lazy lines it has no spelling.
     *
     * @param array<mixed> $node
     * @param string $path
     * @param string $text
     * @param bool $attributes
     *
     * @return string
     */
    private function metadataLeadText(array $node, string $path, string $text, bool $attributes): string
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
    private static function metadataLead(array $children, string $path, string $text): bool
    {
        $first = $children[0] ?? null;
        if (
            !is_array($first) || ($first['type'] ?? null) !== 'smart_punctuation' || ($first['source'] ?? null) !== '---'
            || preg_match('#^/children/\d+$#', $path) !== 1
        ) {
            return false;
        }

        return LineShapes::typedFrontmatter($text, 0, strcspn($text, "\n")) !== null;
    }
}
