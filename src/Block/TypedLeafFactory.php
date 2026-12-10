<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use LogicException;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\AdmonitionKind;
use MarkupCarve\Carve\Ast\Enum\BulletChar;
use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Enum\DirectiveKind;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\Enum\OrderedDelimiter;
use MarkupCarve\Carve\Ast\Enum\OrderedStyle;
use MarkupCarve\Carve\Ast\Enum\SnippetMode;
use MarkupCarve\Carve\Ast\Enum\TaskMark;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\DefinitionDescription;
use MarkupCarve\Carve\Ast\Generated\DefinitionList;
use MarkupCarve\Carve\Ast\Generated\DefinitionTerm;
use MarkupCarve\Carve\Ast\Generated\Directive;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\Frontmatter;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\LeafExtension;
use MarkupCarve\Carve\Ast\Generated\Line;
use MarkupCarve\Carve\Ast\Generated\LineBlock;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\RawBlock;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\ThematicBreak;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\IncludeNodeOptions;
use MarkupCarve\Carve\Ast\Value\ListItemTask;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Diagnostics\TypedFindings;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\Scanner;
use MarkupCarve\Carve\Layout\LayoutFacts;
use MarkupCarve\Carve\Utf8;
use WeakMap;
use function count;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function strlen;

/**
 * Creates closed leaf nodes directly from block frames. The frame remains the mutable parse builder.
 *
 * @internal
 */
final class TypedLeafFactory
{
    public readonly ?TypedPositions $positions;

    public readonly TypedInlineFactory $inlines;

    private TypedTableFactory $tables;

    /**
     * The source name of each named div (`::: tab` is `tab`), which a claim matches on (C2-X-007).
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\Div, string>
     */
    public WeakMap $sourceNames;

    /**
     * @param string $source
     * @param bool $withPositions
     * @param \MarkupCarve\Carve\Diagnostics\TypedFindings|null $findings
     * @param \MarkupCarve\Carve\Layout\LayoutFacts|null $layout
     * @param \MarkupCarve\Carve\Block\OwnLines|null $ownLines
     * @param \MarkupCarve\Carve\Block\TypedPositions|null $positions Positions of an included file, in place of the source's own.
     */
    public function __construct(
        private string $source,
        bool $withPositions = true,
        ?TypedFindings $findings = null,
        private ?LayoutFacts $layout = null,
        ?OwnLines $ownLines = null,
        ?TypedPositions $positions = null,
    ) {
        $this->positions = $withPositions ? $positions ?? new TypedPositions($source) : null;
        $this->inlines = new TypedInlineFactory($source, $this->positions, $findings, $layout, $ownLines);
        $this->tables = new TypedTableFactory($this->positions, $this->inlines, $findings, $layout);
        $this->sourceNames = new WeakMap();
    }

    public function useContext(InlineContext $context): void
    {
        $this->inlines->useContext($context);
    }

    /**
     * @param array<int> $spans
     * @param int $mode
     *
     * @return list<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function pair(array $spans, int $mode): array
    {
        return $this->inlines->pair($spans, $mode);
    }

    /**
     * @param array<int> $spans
     * @param int $mode
     *
     * @return list<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function parseInline(array $spans, int $mode): array
    {
        return $this->inlines->parse($spans, $mode);
    }

    /**
     * Freezes paired builders and empties the list, releasing each builder once its node exists.
     *
     * @param array<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function drainInline(array &$nodes): array
    {
        return $this->inlines->drain($nodes);
    }

    public function create(Frame $frame): Node
    {
        return match ($frame->kind) {
            Frame::THEMATIC => new ThematicBreak(
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::FRONTMATTER => new Frontmatter(
                format: $frame->value,
                value: Utf8::repairIfNeeded($this->body($frame)),
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::COMMENT_LINE => new Comment(
                form: CommentForm::Line,
                value: Utf8::repairIfNeeded($frame->value),
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::COMMENT_BLOCK => new Comment(
                form: CommentForm::Block,
                value: Utf8::repairIfNeeded($this->commentBody($frame)),
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::CODE => $this->code($frame),
            Frame::LINK_DEF, Frame::ABBR_DEF, Frame::SNIPPET_USE => $this->definition($frame),
            Frame::INCLUDE => $this->includeNode($frame),
            Frame::LINE_BLOCK => $this->lineBlock($frame),
            Frame::TABLE => $this->tables->create($frame),
            default => throw new LogicException('Frame kind cannot close as a typed leaf'),
        };
    }

    private function definition(Frame $frame): Node
    {
        return match ($frame->kind) {
            Frame::LINK_DEF => new LinkReferenceDefinition(
                href: Utf8::repairIfNeeded($frame->href),
                key: Utf8::repairIfNeeded($frame->value),
                namespace: 'link',
                tooltip: $frame->tooltip === null ? null : Utf8::repairIfNeeded($frame->tooltip),
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::ABBR_DEF => new AbbreviationDef(
                expansion: Utf8::repairIfNeeded($frame->href),
                key: Utf8::repairIfNeeded($frame->value),
                namespace: 'abbr',
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::SNIPPET_USE => new SnippetUse(
                name: Utf8::repairIfNeeded($frame->value),
                mode: SnippetMode::Block,
                pos: $this->position($frame),
            ),
            default => throw new LogicException('Frame kind is not a typed definition'),
        };
    }

    private function includeNode(Frame $frame): IncludeNode
    {
        $fields = $frame->include;
        $spelling = $fields["\0spelling"] ?? null;
        if (is_array($spelling)) {
            $this->fact(NodeType::IncludeNode, $frame->start, $frame->end, ['optionSpelling' => array_filter($spelling, is_string(...))]);
        }
        $path = $fields['path'] ?? null;
        if (!is_string($path)) {
            throw new LogicException('Include path is missing');
        }
        $section = $fields['section'] ?? null;
        $rawInvalid = $fields['invalid'] ?? null;
        if (($section !== null && !is_string($section)) || ($rawInvalid !== null && !is_array($rawInvalid))) {
            throw new LogicException('Include fields are invalid');
        }
        $invalid = null;
        if ($rawInvalid !== null) {
            $invalid = [];
            foreach ($rawInvalid as $item) {
                if (!is_string($item)) {
                    throw new LogicException('Include invalid option is not text');
                }
                $invalid[] = Utf8::repairIfNeeded($item);
            }
        }

        return new IncludeNode(
            path: Utf8::repairIfNeeded($path),
            section: $section === null ? null : Utf8::repairIfNeeded($section),
            options: $this->includeOptions($frame),
            invalid: $invalid,
            attrs: $this->attributes($frame),
            pos: $this->position($frame),
            lang: $frame->attrs?->lang,
        );
    }

    private function includeOptions(Frame $frame): ?IncludeNodeOptions
    {
        $fields = $frame->include['options'] ?? null;
        if ($fields === null) {
            return null;
        }
        if (!is_array($fields)) {
            throw new LogicException('Include options are invalid');
        }
        $lines = $fields['lines'] ?? null;
        $region = $fields['region'] ?? null;
        $rows = $fields['rows'] ?? null;
        $cols = $fields['cols'] ?? null;
        $shift = $fields['shift'] ?? null;
        $code = $fields['code'] ?? null;
        if (
            ($lines !== null && !is_string($lines)) || ($region !== null && !is_string($region))
            || ($rows !== null && !is_string($rows)) || ($cols !== null && !is_string($cols) && !is_array($cols))
            || ($shift !== null && !is_int($shift) && !is_string($shift))
            || ($code !== null && !is_bool($code) && !is_string($code))
        ) {
            throw new LogicException('Include option has an invalid type');
        }
        if (is_array($cols)) {
            if (!array_is_list($cols)) {
                throw new LogicException('Include columns are not a list');
            }
            foreach ($cols as $column) {
                if (!is_string($column)) {
                    throw new LogicException('Include column is not text');
                }
            }
        }

        return $this->normalizedIncludeOptions($lines, $region, $rows, $cols, $shift, $code);
    }

    /**
     * @param string|null $lines
     * @param string|null $region
     * @param string|null $rows
     * @param list<string>|string|null $cols
     * @param string|int|null $shift
     * @param string|bool|null $code
     */
    private function normalizedIncludeOptions(
        ?string $lines,
        ?string $region,
        ?string $rows,
        array|string|null $cols,
        string|int|null $shift,
        string|bool|null $code,
    ): IncludeNodeOptions {
        return new IncludeNodeOptions(
            lines: $lines === null ? null : Utf8::repairIfNeeded($lines),
            region: $region === null ? null : Utf8::repairIfNeeded($region),
            rows: $rows === null ? null : Utf8::repairIfNeeded($rows),
            cols: is_array($cols) ? array_map(Utf8::repairIfNeeded(...), $cols)
                : ($cols === null ? null : Utf8::repairIfNeeded($cols)),
            shift: is_string($shift) ? Utf8::repairIfNeeded($shift) : $shift,
            code: is_string($code) ? Utf8::repairIfNeeded($code) : $code,
        );
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     * @param string|null $generatedId
     */
    public function inlineParent(
        Frame $frame,
        array $children,
        ?string $generatedId = null,
    ): Paragraph|Heading|DefinitionTerm|SnippetDefinition|LeafExtension {
        return $this->inlines->inlineParent($frame, $children, $generatedId);
    }

    private function lineBlock(Frame $frame): LineBlock
    {
        $comments = $frame->hiddenComments;
        if ($frame->lineComment !== null) {
            $comments[] = $frame->lineComment;
        }
        $children = [];
        $commentIndex = 0;
        $count = count($frame->spans);
        for ($at = 0; $at < $count; $at += 2) {
            $start = $frame->spans[$at];
            while (isset($comments[$commentIndex]) && $comments[$commentIndex]->start < $start) {
                $children[] = $this->lineBlockComment($comments[$commentIndex++]);
            }
            $children[] = $this->line($start, $frame->spans[$at + 1], array_values($frame->lazyLineComments[$at] ?? []));
        }
        while (isset($comments[$commentIndex])) {
            $children[] = $this->lineBlockComment($comments[$commentIndex++]);
        }

        return new LineBlock(
            children: $children,
            attrs: $this->attributes($frame),
            pos: $this->position($frame),
            lang: $frame->attrs?->lang,
        );
    }

    private function lineBlockComment(Frame $frame): Comment
    {
        $node = $this->create($frame);
        if (!$node instanceof Comment) {
            throw new LogicException('A line block comment did not close as a comment');
        }
        $frame->handle = $node;

        return $node;
    }

    /**
     * @param int $start
     * @param int $end
     * @param list<array{0: int, 1: int, 2: string}> $lazyComments
     */
    private function line(int $start, int $end, array $lazyComments = []): Line
    {
        if ($end <= $start && $lazyComments === []) {
            return new Line([]);
        }
        $children = $end <= $start ? [] : $this->inlines->plainInline([$start, $end], mode: Scanner::LINE_BLOCK);
        if ($lazyComments !== []) {
            $this->fact(NodeType::Line, $start, $lazyComments[count($lazyComments) - 1][1], ['lazyComments' => $lazyComments]);
        }
        foreach ($lazyComments as [$commentStart, $commentEnd, $value]) {
            $children[] = new Comment(
                form: CommentForm::Line,
                value: Utf8::repairIfNeeded($value),
                pos: $this->positions?->typedPosition($commentStart, $commentEnd),
            );
        }

        return new Line(
            children: $children,
            pos: $children === [] ? null : $this->positions?->typedPosition(
                $start,
                $lazyComments === [] ? $end : $lazyComments[count($lazyComments) - 1][1],
            ),
        );
    }

    /**
     * Comments that followed a captioned figure group or pipe table stay inside it.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param list<\MarkupCarve\Carve\Ast\Node> $followers
     *
     * @throws \LogicException
     */
    public function withFollowers(Node $node, array $followers): Node
    {
        if ($followers === []) {
            return $node;
        }
        $comments = [];
        foreach ($followers as $follower) {
            $comments[] = $follower instanceof Comment
                ? $follower : throw new LogicException('Caption followers must be comments');
        }

        return match (true) {
            $node instanceof FigureGroup => $node->withChildren([...$node->children, ...$comments]),
            $node instanceof Table => $node->withChildren([...$node->children, ...$comments]),
            default => throw new LogicException('Only figure groups and tables keep caption followers'),
        };
    }

    public function withCaption(Node $target, Frame $caption, Frame $frame, bool $hardBreaks = false): Node
    {
        return $this->inlines->withCaption($target, $caption, $frame, $hardBreaks);
    }

    public function captionCopy(Frame $caption, bool $hardBreaks): Caption
    {
        return $this->inlines->captionCopy($caption, $hardBreaks);
    }

    /**
     * @param array<int> $spans
     * @param bool $hardBreaks
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function plainInline(array $spans, bool $hardBreaks = false): array
    {
        return $this->inlines->plainInline($spans, $hardBreaks);
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param list<\MarkupCarve\Carve\Ast\Node> $children
     *
     * @throws \LogicException
     * @throws \LogicException
     */
    public function container(Frame $frame, array $children): Node
    {
        return match ($frame->kind) {
            Frame::QUOTE => $this->quote($frame, $children),
            Frame::FOOTNOTE => new Footnote(
                children: $this->blockChildren($children),
                key: Utf8::repairIfNeeded($frame->value),
                namespace: 'footnote',
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::LIST => $this->listNode($frame, $children),
            Frame::ITEM => new ListItem(
                children: $this->blockChildren($children),
                task: $frame->task === null ? null : new ListItemTask(TaskMark::from($frame->task)),
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::DLIST => new DefinitionList(
                children: $children,
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::DESC => new DefinitionDescription(
                children: $this->blockChildren($children),
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::DIV => $this->div($frame, $children),
            default => throw new LogicException('Frame kind cannot close as a typed container'),
        };
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param list<\MarkupCarve\Carve\Ast\Node> $children
     */
    private function quote(Frame $frame, array $children): BlockQuote
    {
        $this->quoteFact($frame);

        return new BlockQuote(
            children: $this->blockChildren($children),
            attrs: $this->attributes($frame),
            pos: $this->position($frame),
            lang: $frame->attrs?->lang,
        );
    }

    private function named(Div $div, string $name): Div
    {
        if ($name !== '') {
            $this->sourceNames[$div] = $name;
        }

        return $div;
    }

    /**
     * Close a basic fenced container after its children have become readonly.
     *
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param list<\MarkupCarve\Carve\Ast\Node> $children
     *
     * @throws \LogicException
     */
    private function div(Frame $frame, array $children): Node
    {
        $title = $this->fencedTitle($frame);
        $attrs = new Attrs();
        if ($frame->nameClass !== '') {
            $attrs->classes[] = $frame->nameClass;
        }
        if ($frame->attrs !== null) {
            $attrs->merge($frame->attrs);
        }
        if ($frame->sigilClass !== '') {
            $attrs->classes[] = $frame->sigilClass;
        }
        $blocks = $this->blockChildren($children);
        $kind = NodeType::tryFrom($frame->node);
        if ($kind === NodeType::BlockQuote) {
            $this->fact($kind, $frame->start, $frame->end, ['fenced' => true]);
        } elseif ($kind !== null && in_array('hardbreaks', $attrs->classes, true)) {
            $this->fact($kind, $frame->start, $frame->end, ['hardBreakOpener' => $frame->sigilClass === 'hardbreaks']);
        }

        return match ($kind) {
            NodeType::Div => $this->named(new Div(
                children: $blocks,
                title: $title,
                groupLabel: $frame->label === null ? null : Utf8::repairIfNeeded($frame->label),
                attrs: $attrs->finishTyped(),
                pos: $this->position($frame),
                lang: $attrs->lang,
            ), $frame->nameClass),
            NodeType::BlockQuote => new BlockQuote(
                children: $blocks,
                attrs: $attrs->finishTyped(),
                pos: $this->position($frame),
                lang: $attrs->lang,
            ),
            NodeType::FigureGroup => new FigureGroup(
                children: $blocks,
                attrs: $attrs->finishTyped(),
                pos: $this->position($frame),
                lang: $attrs->lang,
            ),
            NodeType::Admonition => new Admonition(
                children: $blocks,
                kind: AdmonitionKind::from($frame->divKind),
                title: $title,
                groupLabel: $frame->label === null ? null : Utf8::repairIfNeeded($frame->label),
                attrs: $attrs->finishTyped(),
                pos: $this->position($frame),
                lang: $attrs->lang,
            ),
            NodeType::Directive => new Directive(
                children: $blocks,
                kind: DirectiveKind::from($frame->divKind),
                title: $title,
                groupLabel: $frame->label === null ? null : Utf8::repairIfNeeded($frame->label),
                attrs: $attrs->finishTyped(),
                pos: $this->position($frame),
                lang: $attrs->lang,
            ),
            default => throw new LogicException('Fenced container needs typed closure'),
        };
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>|null
     */
    private function fencedTitle(Frame $frame): ?array
    {
        if ($frame->title === null) {
            return null;
        }

        return $this->plainInline($frame->title);
    }

    /**
     * List children are list items, which are nodes outside the block-content union.
     *
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param list<\MarkupCarve\Carve\Ast\Node> $children
     */
    private function listNode(Frame $frame, array $children): ListNode
    {
        return new ListNode(
            children: $children,
            marker: $this->listMarker($frame),
            spacing: $frame->loose ? ListSpacing::Loose : ListSpacing::Tight,
            attrs: $this->attributes($frame),
            pos: $this->position($frame),
            lang: $frame->attrs?->lang,
        );
    }

    /**
     * C2-L-017: the layout fact of a quote, recorded when it closes.
     */
    public function quoteFact(Frame $frame): void
    {
        $this->layout?->add(NodeType::BlockQuote, $frame->start, $frame->end, ['fenced' => false]);
    }

    /**
     * A list's marker; a `start` attribute it takes as its value leaves the attributes. Read before them.
     *
     * @throws \LogicException
     */
    public function listMarker(Frame $frame): ListNodeMarkerOrdered|ListNodeMarkerBullet
    {
        $marker = $frame->marker;
        if ($marker === null) {
            throw new LogicException('List marker is missing');
        }
        $value = $marker->value < 0 ? 1 : $marker->value;
        $written = $frame->attrs?->get('start');
        if (
            $marker->ordered && $written !== null && $written !== '' && strlen($written) <= 9
            && ctype_digit($written) && ($marker->style === '1' || (int)$written >= 1)
        ) {
            $value = (int)$written;
            $frame->attrs->remove('start');
        }
        if ($marker->ordered) {
            // C2-L-016: the form of the first marker.
            $this->fact(NodeType::ListNode, $frame->start, $frame->end, ['bare' => $marker->value < 0]);
        }

        return $marker->ordered
            ? new ListNodeMarkerOrdered(
                'ordered',
                OrderedStyle::from($marker->style),
                OrderedDelimiter::from($marker->delimiter),
                $value === 1 ? null : $value,
            )
            : new ListNodeMarkerBullet('bullet', BulletChar::from($marker->char));
    }

    /**
     * A block container accepts only block content. List items remain in their list frame.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $children
     *
     * @throws \LogicException
     *
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>
     */
    public function blockChildren(array $children): array
    {
        foreach ($children as $child) {
            if (!$child instanceof BlockContent) {
                throw new LogicException('Typed block content is required');
            }
        }

        return $children;
    }

    private function code(Frame $frame): RawBlock|CodeBlock|Table
    {
        if ($frame->delimited !== '') {
            return $this->tables->delimited($frame, $this->body($frame));
        }
        if ($frame->raw !== null) {
            return $this->rawBlock($frame);
        }

        return new CodeBlock(
            value: Utf8::repairIfNeeded($this->body($frame)),
            syntax: $frame->syntax === '' ? null : $frame->syntax,
            title: $this->codeTitle($frame),
            groupLabel: $frame->label === null ? null : Utf8::repairIfNeeded($frame->label),
            attrs: $this->attributes($frame),
            pos: $this->position($frame),
            lang: $frame->attrs?->lang,
        );
    }

    /**
     * Code fence titles are plain text with punctuation escapes, so they close without an inline scan.
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>|null
     */
    private function codeTitle(Frame $frame): ?array
    {
        if ($frame->title === null) {
            return null;
        }
        [$start, $end] = $frame->title;
        $raw = substr($this->source, $start, max(0, $end - $start));
        $value = (string)preg_replace('/\\\\([!-\/:-@\[-`{-~])/', '$1', $raw);

        return [new Text(Utf8::repairIfNeeded($value), pos: $value === $raw ? $this->positions?->typedPosition($start, $end) : null)];
    }

    private function rawBlock(Frame $frame): RawBlock
    {
        if ($frame->raw === null || $frame->delimited !== '') {
            throw new LogicException('Only raw code frames close as raw blocks');
        }

        return new RawBlock(
            format: $frame->raw,
            value: Utf8::repairIfNeeded($this->body($frame)),
            attrs: $this->attributes($frame),
            pos: $this->position($frame),
            lang: $frame->attrs?->lang,
        );
    }

    public function attributes(Frame $frame): ?Attributes
    {
        return $frame->attrs?->finishTyped();
    }

    /**
     * Opens a claimable frame for `ClaimScope`; false for any other frame or a parse without a scope.
     */
    public function enterClaim(Frame $frame): bool
    {
        $scope = $this->positions?->scope;
        if ($scope === null || !$scope->claims($frame)) {
            return false;
        }
        $scope->depth++;

        return true;
    }

    public function leaveClaim(): void
    {
        $scope = $this->positions?->scope;
        if ($scope !== null) {
            $scope->depth--;
        }
    }

    public function claimScope(): ?ClaimScope
    {
        return $this->positions?->scope;
    }

    public function position(Frame $frame): ?Position
    {
        return $this->positions === null || $this->positions->scope?->depth === 0
            ? null : $this->positions->typedPosition($frame->start, $frame->end);
    }

    /**
     * C2-L-016 to C2-L-018: a fact only the parse knows, for the source-layout record.
     *
     * @param \MarkupCarve\Carve\Ast\NodeType $kind
     * @param int $start
     * @param int $end
     * @param array<string, bool|int|string|array<array-key, int|string|array<array-key, int|string>>> $facts
     */
    private function fact(NodeType $kind, int $start, int $end, array $facts): void
    {
        $this->layout?->add($kind, $start, $end, $facts);
    }

    private function body(Frame $frame): string
    {
        $parts = [];
        $count = count($frame->spans);
        for ($at = 0; $at < $count; $at += 2) {
            $parts[] = substr($this->source, $frame->spans[$at], $frame->spans[$at + 1] - $frame->spans[$at]);
        }

        return $parts === [] ? '' : implode("\n", $parts) . "\n";
    }

    private function commentBody(Frame $frame): string
    {
        $body = $this->body($frame);

        return $body === '' ? '' : substr($body, 0, -1);
    }
}
