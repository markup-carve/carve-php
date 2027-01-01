<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Writer\Check\ReadForms;

/**
 * @internal
 */
trait BlocksRules5
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_DIV_ADMONITION_AND_3 = [
        NodeType::Div,
        NodeType::Admonition,
        NodeType::Directive,
        NodeType::FigureGroup,
        NodeType::LineBlock,
    ];

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     * @param string $marker
     * @param bool $tight
     *
     * @return void
     */
    private function listItem(Node $node, string $path, string $prefix, string $marker, bool $tight): void
    {
        $this->checkAttrs($node, $path);
        // C2-W-051: the attributes of an item are glued to its marker.
        $head = $marker . BraceBlock::of($node);
        // C2-W-025, C2-B-040: an uppercase marker with a dot takes two spaces.
        $gap = strlen($marker) >= 2 && str_ends_with($marker, Shape::DOT) && ctype_upper($marker[0]) ? '  ' : ' ';
        $task = $this->w->read->isTask($node);
        $box = $task ? '[' . ($this->w->read->taskMark($node) ?? ' ') . '] ' : '';
        $this->w->boxLead = !$task ? ($this->w->lead ?? $prefix) . $head . $gap : null;
        // C2-B-043: a bare dot right behind a bare dot opens no list, so a list first in this body takes numbers.
        $this->w->bareDotLead = $marker === Shape::DOT && !$task ? ($this->w->lead ?? $prefix) . $head . $gap : null;
        $this->looseListItemDepth += (int)!$tight;
        try {
            $this->body($node, $path, $prefix, $head . $gap . $box, strlen($marker) + strlen($gap), $tight);
        } finally {
            $this->looseListItemDepth -= (int)!$tight;
        }
    }

    private function lists(): Lists
    {
        return $this->lists ??= new Lists($this->w);
    }

    /**
     * C2-W-060, C2-W-114: terms and descriptions with no blank line between them.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function definitionList(Node $node, string $path, string $prefix): void
    {
        $read = $this->w->read;
        $entries = $read->childList($node);
        if ($entries === []) {
            $this->w->lose($path, 'definition_list', null);

            return;
        }
        $first = null;
        foreach ($entries as $entry) {
            if (!$entry instanceof Comment && !$this->isLeftOut($entry)) {
                $first = $entry;

                break;
            }
        }
        if ($first instanceof DefinitionTerm) {
            $this->loseMergedAttrs($node, $first, $path);
        }
        $this->attributeLine($node, $path, $this->attributePrefix($path, $prefix));
        $this->w->openingTerm = $this->openingTerm($entries, $path);
        $this->untrackedDepth++;
        try {
            // C2-B-067: entries opened behind a marker-line lead stand at that lead's column.
            $this->siblings($entries, $path . '/children', $prefix . str_repeat(' ', $this->leadColumns($prefix)), self::ENTRIES);
        } finally {
            $this->untrackedDepth--;
        }
        foreach ((new ReadForms())->losses($node, $path) as [$lost, $type]) {
            $this->w->lose($lost, $type, null);
        }
    }

    /**
     * C2-W-117: the path of the term that the list is written with first. Below another entry the attribute line of a
     * term reads back as text or ends the list.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $entries
     * @param string $path
     */
    private function openingTerm(array $entries, string $path): ?string
    {
        foreach ($entries as $at => $entry) {
            if ($entry instanceof DefinitionDescription) {
                return null;
            }
            if ($entry instanceof DefinitionTerm && !$this->isLeftOut($entry)) {
                return $path . '/children/' . $at;
            }
        }

        return null;
    }

    private function isLeftOut(Node $entry): bool
    {
        $children = $entry instanceof DefinitionTerm ? $this->w->read->leafChildren($entry) : [];

        return $entry instanceof DefinitionTerm && ($this->onlyBlankText($children) || $this->holdNoContent($entry, $children));
    }

    /**
     * C2-W-117: the attribute line of a first term is read as one of its list. There an id, a key or a language replaces
     * that of the list and a class is added to its classes.
     */
    private function loseMergedAttrs(Node $list, DefinitionTerm $term, string $path): void
    {
        $read = $this->w->read;
        $id = $read->attrId($term);
        $inList = [];
        foreach ($read->attrKeyValues($list) as [$key, $value]) {
            $inList[strtolower($key)] = $value;
        }
        $changes = $read->attrClasses($term) !== [] || ($id !== null && $id !== $read->attrId($list));
        foreach ($read->attrKeyValues($term) as [$key, $value]) {
            $changes = $changes || ($inList[strtolower($key)] ?? null) !== $value;
        }
        if ($changes && $read->has($list, 'attrs')) {
            $this->w->lose($path, 'definition_list', 'attrs');
        }
        $lang = $read->lang($list);
        if ($lang !== null && $lang !== ($read->lang($term) ?? $lang)) {
            $this->w->lose($path, 'definition_list', 'lang');
        }
    }

    /**
     * The longest colon run among the fenced containers below `node`, or 0 (C2-W-039). The blocks of an expanded
     * include have none: the writer writes the directive (C2-N-080).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return int
     */
    private function runsBelow(Node $node, string $path): int
    {
        if (isset($this->longestRunByPath[$path])) {
            return $this->longestRunByPath[$path];
        }
        $read = $this->w->read;
        $longest = 0;
        foreach ($read->childList($node) as $at => $child) {
            if ($child instanceof IncludeNode) {
                continue;
            }
            if ($child instanceof BlockExtension) {
                $longest = max($longest, $this->extensionRun($child));

                continue;
            }
            $below = $this->runsBelow($child, $path . '/children/' . $at);
            $longest = max($longest, $this->hasColonRun($child, $path . '/children/' . $at) ? max(Shape::DIV_MIN, $below + 1) : $below);
        }

        return $this->longestRunByPath[$path] = $longest;
    }

    /**
     * The colon run of the source form of an extension node, or 0 where that form has none.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return int
     */
    private function extensionRun(Node $node): int
    {
        $read = $this->w->read;
        $body = $read->sourceBody($node);
        if (
            $read->sourceForm($node) !== 'div' || $body === null
            || ExtensionSource::titlePart('div', $read->sourceTitle($node)) === null
        ) {
            return 0;
        }

        return strlen($this->sourceRun('div', $this->sourceLines('div', $body)));
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return bool
     */
    private function hasColonRun(Node $node, string $path): bool
    {
        $type = $this->w->read->kind($node);
        if ($type === NodeType::BlockQuote) {
            return $this->w->entry($path)?->fenced === true;
        }

        return in_array($type, self::KINDS_DIV_ADMONITION_AND_3, true);
    }

    /**
     * A block between an opener and a closer of one colon run. C2-W-032: an empty body is one blank line.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     * @param string $opener
     * @param bool $blankWhenEmpty
     * @param \Closure(): void $write
     *
     * @return void
     */
    private function fenced(Node $node, string $path, string $prefix, string $opener, bool $blankWhenEmpty, Closure $write): void
    {
        $run = str_repeat(Shape::COLON, max(Shape::DIV_MIN, $this->runsBelow($node, $path) + 1));
        $this->w->emit($prefix, $run . $opener);
        $mark = count($this->w->lines);
        $this->fencedAncestors++;
        $priorRun = $this->fenceRun;
        $this->fenceRun = strlen($run);
        // C2-B-015: a list marker interrupts a paragraph only where the paragraph's container is an open list's item.
        $priorOwner = $this->bodyOwner;
        $this->bodyOwner = 'fenced';
        try {
            $write();
        } finally {
            $this->fencedAncestors--;
            $this->fenceRun = $priorRun;
            $this->bodyOwner = $priorOwner;
        }
        if (count($this->w->lines) === $mark && $blankWhenEmpty) {
            $this->w->emit($prefix, '');
        }
        if (!isset($this->w->openFences[$path])) {
            $this->w->emit($prefix, $run);
        }
    }

    /**
     * C2-W-031, C2-W-082: a quote with `>` lines, or as a quote fence where the sidecar records that form.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function blockQuote(Node $node, string $path, string $prefix): void
    {
        $this->attributeLine($node, $path, $prefix);
        $children = $this->w->read->childList($node);
        $fenced = $this->w->entry($path)?->fenced === true;
        $this->fencedQuotes[spl_object_id($node)] = $fenced;
        if ($fenced) {
            $inside = count($children) - $this->commentsBelowCloser($node, $children);
            $this->fenced(
                $node,
                $path,
                $prefix,
                ' >',
                false,
                fn () => $this->blocks(array_slice($children, 0, $inside), $path . '/children', $prefix),
            );
            foreach (array_slice($children, $inside, null, true) as $at => $late) {
                $this->comment($late, $path . '/children/' . $at, $prefix);
            }
        } elseif ($children === []) {
            $this->w->emit($prefix, Shape::QUOTE);
        } else {
            $this->w->lead = ($this->w->lead ?? $prefix) . '> ';
            $this->w->leadSkip = $this->columnsOf($this->w->lead) - mb_strlen($prefix, 'UTF-8') - 2;
            $this->blocks($children, $path . '/children', $prefix . '> ');
            if ($this->w->lead !== null) {
                $this->w->emit($prefix, '');
            }
        }
        $this->caption($this->w->read->node($node, 'caption'), $path . '/caption', $prefix);
    }

    /**
     * C2-A-082: the number of comments at the end of a fenced quote that stand between its closer and its caption: those
     * that a list above them would read in (C2-B-138). Every other comment stands inside the fence.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     *
     * @return int
     */
    private function commentsBelowCloser(Node $node, array $children): int
    {
        if (!$this->hasCaption($node)) {
            return 0;
        }
        $first = count($children);
        while ($first > 0 && $children[$first - 1] instanceof Comment) {
            $first--;
            if (!$this->spellsBelowCloser($children[$first])) {
                return 0;
            }
        }
        if ($first === 0 || $first === count($children) || !$this->isReadIntoContainer($children[$first - 1], $children[$first])) {
            return 0;
        }

        return count($children) - $first;
    }

    /**
     * C2-B-137: whether the caption still reaches across the comment. A region marker line and an attribute line end the
     * quote, so the caption below them would be lost. A supplied value is tested as `comment()` writes it; a CR in it can
     * become part of the line ending and leave a marker line.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return bool
     */
    private function spellsBelowCloser(Node $node): bool
    {
        $read = $this->w->read;
        $value = rtrim(str_replace("\n", ' ', $read->value($node)), " \t");

        return $read->form($node) === 'line' && !str_contains($value, "\r") && BraceBlock::of($node) === ''
            && !$this->isRegionMarker(new Comment(CommentForm::Line, $value));
    }

    /**
     * C2-B-119: the quoted title of an opener is one line of inline content.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return string
     */
    private function titleTail(Node $node, string $path): string
    {
        $title = null;
        $inlines = $this->w->read->nodes($node, 'title');
        if ($inlines !== null) {
            $c = $this->context($inlines, false);
            $c->blockLines = false;
            $c->bareBreaks = false;
            $c->hardLines = false;
            $outer = $this->w->takeSmartRun();
            $title = $this->inline->content($inlines, $path . '/title', $c, 0x22);
            // C2-I-102, C2-W-040: no line ending stands behind a hard break that ends a title.
            if (end($inlines) instanceof HardBreak && str_ends_with($title, "\\\n")) {
                $title = substr($title, 0, -1) . ' ';
            }
            if ($this->w->takeSmartRun()) {
                SmartReadBack::leafReadBack($this->w, $inlines, $title, $path, 'title');
            }
            $this->w->smartRun = $outer;
        }

        return $this->openerTail($node, $path, $title, $title === null ? '' : self::titleQuotes($title) . $this->w->closerGap($title));
    }

    /**
     * C2-W-040: a double quote the title reader would take as the closing one takes a backslash. Markup such as a link
     * title or an attribute value writes it bare; the inline writer already escapes one of text.
     */
    public static function titleQuotes(string $spelled): string
    {
        if (!str_contains($spelled, Position::OUTPUT_QUOTE)) {
            return $spelled;
        }
        $out = '';
        $from = 0;
        $length = strlen($spelled);
        for ($at = 0; $at < $length; $at++) {
            if ($spelled[$at] === Atom::ESCAPE) {
                $at++;
            } elseif ($spelled[$at] === Shape::TITLE_CLOSE) {
                $out .= substr($spelled, $from, $at - $from) . '\\';
                $from = $at;
            }
        }

        return $out . substr($spelled, $from);
    }

    /**
     * C2-W-039, C2-W-120: the name of a plain div is its first class, where that class can be a name.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return string|null
     */
    private function divName(Node $node): ?string
    {
        return $this->w->divNames()->of($this->w->read->classes($node));
    }

    /**
     * C2-W-081: the opener of a hard-break block stands for the class, which it adds last (C2-A-068). With no fact it
     * is used only for a div without a name.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return bool
     */
    private function usesHardBreakOpener(Node $node, string $path): bool
    {
        $classes = $this->w->read->classes($node);
        if (end($classes) !== 'hardbreaks' || $this->w->read->has($node, 'title') || $this->w->read->has($node, 'groupLabel')) {
            return false;
        }

        $opener = $this->w->entry($path)->hardBreakOpener ?? $this->w->divNames()->leaveOpener($classes);

        return $opener && !$this->softBreakBelow($node);
    }

    /**
     * C2-L-034: with no fact the opener is used only when every line break in the div is a hard break.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return bool
     */
    private function softBreakBelow(Node $node): bool
    {
        foreach ($this->w->read->childList($node) as $child) {
            if ($child instanceof SoftBreak || $this->softBreakBelow($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function div(Node $node, string $path, string $prefix): void
    {
        $classes = $this->w->read->classes($node);
        $children = $this->w->read->childList($node);
        if ($this->usesHardBreakOpener($node, $path)) {
            $this->attributeLine($node, $path, $prefix, ['skipClasses' => [count($classes) - 1]]);
            $this->fenced($node, $path, $prefix, ' \\', true, function () use ($children, $path, $prefix): void {
                $outer = $this->bareBreaks;
                $this->bareBreaks = true;
                $this->blocks($children, $path . '/children', $prefix);
                $this->bareBreaks = $outer;
            });

            return;
        }
        $named = $this->divName($node);
        $name = $this->w->prewritten === $path && $named !== null && BraceBlock::of($node, ['skipClasses' => [0]]) === ''
            ? null : $named;
        $this->attributeLine($node, $path, $prefix, $name === null ? [] : ['skipClasses' => [0]]);
        $opener = ($name === null ? '' : ' ' . $name) . $this->titleTail($node, $path);
        $outer = $this->hardLines;
        $this->hardLines = $outer || in_array('hardbreaks', $classes, true);
        $this->fenced($node, $path, $prefix, $opener, true, fn () => $this->blocks($children, $path . '/children', $prefix));
        $this->hardLines = $outer;
    }

    /**
     * C2-W-039: an admonition and a directive are named by their kind.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function namedDiv(Node $node, string $path, string $prefix): void
    {
        $this->attributeLine($node, $path, $prefix);
        $read = $this->w->read;
        if ($read->has($node, 'tocTarget')) {
            $this->w->lose($path, 'directive', 'tocTarget');
        }
        $children = $read->childList($node);
        $opener = ' ' . ($read->string($node, 'kind') ?? '') . $this->titleTail($node, $path);
        $this->fenced($node, $path, $prefix, $opener, true, fn () => $this->blocks($children, $path . '/children', $prefix));
    }

    /**
     * C2-W-059: the comments between a figure group and its caption stand between the closer and the caption line.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function figureGroup(Node $node, string $path, string $prefix): void
    {
        if ($this->figureGroupDepth > 0) {
            $this->w->lose($path, 'figure_group', null);
        }
        $this->attributeLine($node, $path, $prefix);
        $read = $this->w->read;
        $children = $read->childList($node);
        $count = count($children);
        $after = 0;
        while (
            $this->hasCaption($node) && $after < $count
            && $children[$count - 1 - $after] instanceof Comment
        ) {
            $after++;
        }
        $inside = array_slice($children, 0, $count - $after);
        $this->fenced($node, $path, $prefix, ' figure', true, function () use ($inside, $path, $prefix): void {
            $this->figureGroupDepth++;
            try {
                $this->blocks($inside, $path . '/children', $prefix);
            } finally {
                $this->figureGroupDepth--;
            }
        });
        for ($at = $count - $after; $at < $count; $at++) {
            $this->comment($children[$at], $path . '/children/' . $at, $prefix);
        }
        $this->caption($this->w->read->node($node, 'caption'), $path . '/caption', $prefix);
    }

    /**
     * C2-W-059, C2-A-082: a code block with a caption, the comments that follow it, then the caption.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     * @param string $path
     * @param string $prefix
     *
     * @return int
     */
    private function captionedCode(array $nodes, int $at, string $path, string $prefix): int
    {
        $read = $this->w->read;
        $node = $nodes[$at];
        if ($node instanceof CodeBlock) {
            $this->codeBlock($node, $path . '/' . $at, $prefix, false);
        } elseif (!$this->blockExtension($node, $path . '/' . $at, $prefix, false)) {
            return $at;
        }
        $last = $at;
        for (
            $next = $nodes[$last + 1] ?? null; ($next instanceof Node) && $next instanceof Comment
            && $read->form($next) === 'line'; $next = $nodes[$last + 1] ?? null
        ) {
            $last++;
            $this->comment($next, $path . '/' . $last, $prefix);
        }
        $this->extensionCaption($node, $path . '/' . $at, $prefix);

        return $last;
    }

    /**
     * C2-W-032, C2-W-080: one line of source per `line`; an empty line block has its closer below its opener.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     *
     * @return void
     */
    private function lineBlock(Node $node, string $path, string $prefix): void
    {
        $this->attributeLine($node, $path, $prefix);
        $read = $this->w->read;
        $lines = $read->childList($node);
        $this->fenced($node, $path, $prefix, ' |', false, function () use ($read, $lines, $path, $prefix): void {
            $outerBreaks = $this->bareBreaks;
            $this->bareBreaks = true;
            foreach ($lines as $at => $line) {
                if ($line instanceof Comment) {
                    $this->comment($line, $path . '/children/' . $at, $prefix);

                    continue;
                }
                $inlines = $read->leafChildren($line);
                $lazy = $this->takeLazyComments($inlines, $path . '/children/' . $at . '/children/');
                // C2-W-151: text of only spaces and tabs at the end of the line is dropped, so a hard break before it ends the line.
                $blanks = [];
                while ($inlines !== [] && $this->blankText(end($inlines))) {
                    $blank = $read->value(array_pop($inlines));
                    if ($blank !== '') {
                        $blanks[] = $path . '/children/' . $at . '/children/' . count($inlines);
                    }
                }
                $c = $this->context($inlines, true);
                $c->inLineBlock = true;
                $outer = $this->w->takeSmartRun();
                $text = $this->inline->content($inlines, $path . '/children/' . $at . '/children', $c, -1);
                // C2-B-123: bare, a line of three or more colons closes the line block. C2-W-090 escapes its first
                // colon, also behind the spaces that C2-B-130 keeps as content (carve#6944); a tab there has no spelling.
                if (preg_match('/^[ \t]*' . Shape::COLON . '{' . Shape::DIV_MIN . ',}[ \t]*$/', $text) === 1) {
                    $lead = strspn($text, ' ');
                    if ($text[$lead] === Shape::COLON) {
                        $text = substr($text, 0, $lead) . '\\' . substr($text, $lead);
                    } else {
                        $this->w->lose($path . '/children/' . $at . '/children/0', 'text', null);
                        $this->w->lose('', 'document', null);
                    }
                }
                $text = $this->endContent($text, $inlines, $c);
                $this->loseEnd($inlines, $path . '/children/' . $at);
                if ($this->w->takeSmartRun()) {
                    SmartReadBack::leafReadBack($this->w, $inlines, $text, $path . '/children/' . $at, 'line');
                }
                $this->w->smartRun = $outer;
                $this->w->emitLines($prefix, '', $text);
                if ($lazy !== []) {
                    // A lazy line would join the line above an empty one.
                    $spelled = $prefix !== '' && $text !== '';
                    foreach ($lazy as $lazyPath => $comment) {
                        $this->lazyComment($comment, $lazyPath, $spelled);
                    }
                    // The spaces before the comment do not end the line in the tree.
                    foreach ($blanks as $blank) {
                        $this->w->lose($blank, 'text', 'value');
                    }
                }
            }
            $this->bareBreaks = $outerBreaks;
        });
    }

    /**
     * Takes the run of line comments that ends a line of a line block off its inlines, by path in source order: each is
     * a lazy line below the line (carve#6472). `LineBlockComments` left out any other line comment of the line.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $inlines
     * @param string $path
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private function takeLazyComments(array &$inlines, string $path): array
    {
        $read = $this->w->read;
        $isLine = static fn (mixed $node): bool => $node instanceof Node && $node instanceof Comment
            && $read->form($node) === 'line';
        $lazy = [];
        for ($last = end($inlines); $isLine($last); $last = end($inlines)) {
            if (!$last instanceof Node) {
                break;
            }
            $lazy[$path . (count($inlines) - 1)] = $last;
            array_pop($inlines);
        }

        return array_reverse($lazy, true);
    }

    /**
     * C2-B-024: a line comment at the end of a line of a stanza is a lazy comment-only line, which its containers do not
     * own. At the top level every line is owned, and in a line without other content it would join the line above
     * (carve#8649), so it has no spelling there.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param bool $spelled
     *
     * @return void
     */
    private function lazyComment(Node $node, string $path, bool $spelled): void
    {
        if (!$spelled) {
            $this->w->lose($path, 'comment', null);

            return;
        }
        $value = $this->w->read->value($node);
        if (str_contains($value, "\n")) {
            $this->w->lose($path, 'comment', 'value');
            $value = str_replace("\n", ' ', $value);
        }
        $kept = rtrim($value, " \t");
        if ($kept !== $value) {
            $this->w->lose($path, 'comment', 'value');
        }
        $this->w->emit('', $kept === '' ? Shape::LINE_COMMENT : Shape::LINE_COMMENT . ' ' . $kept);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     *
     * @return bool
     */
    private function onlyBlankText(array $children): bool
    {
        foreach ($children as $child) {
            if (!$this->blankText($child)) {
                return false;
            }
        }

        return true;
    }
}
