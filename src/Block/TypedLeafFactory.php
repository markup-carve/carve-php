<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use LogicException;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\DefinitionDescription;
use MarkupCarve\Carve\Ast\Generated\DefinitionList;
use MarkupCarve\Carve\Ast\Generated\DefinitionTerm;
use MarkupCarve\Carve\Ast\Generated\Directive;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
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
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\ThematicBreak;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\IncludeNodeOptions;
use MarkupCarve\Carve\Ast\Value\ListItemTask;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Ast\Value\SnippetDefinitionAttrs;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Inline\Content;
use MarkupCarve\Carve\Inline\Finisher;
use MarkupCarve\Carve\Inline\Scanner;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Utf8;

/**
 * Creates closed leaf nodes directly from block frames. The frame remains the mutable parse builder.
 *
 * @internal
 */
final class TypedLeafFactory
{
    private ?TreeEncoder $positions;

    public function __construct(private string $source, bool $withPositions = true)
    {
        $this->positions = $withPositions ? TreeEncoder::positions($source) : null;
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
                form: 'line',
                value: Utf8::repairIfNeeded($frame->value),
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::COMMENT_BLOCK => new Comment(
                form: 'block',
                value: Utf8::repairIfNeeded($this->commentBody($frame)),
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::CODE => $this->code($frame),
            Frame::LINK_DEF, Frame::ABBR_DEF, Frame::SNIPPET_USE => $this->definition($frame),
            Frame::INCLUDE => $this->includeNode($frame),
            Frame::LINE_BLOCK => $this->lineBlock($frame),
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
                mode: 'block',
                pos: $this->position($frame),
            ),
            default => throw new LogicException('Frame kind is not a typed definition'),
        };
    }

    private function includeNode(Frame $frame): IncludeNode
    {
        $fields = $frame->include;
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

        return new IncludeNodeOptions(
            lines: $lines,
            region: $region,
            rows: $rows,
            cols: $cols,
            shift: $shift,
            code: $code,
        );
    }

    /**
     * The inline pass supplies the generated children before this block subtree closes.
     *
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     *
     * @throws \LogicException
     */
    public function inlineParent(Frame $frame, array $children): Paragraph|Heading|DefinitionTerm|SnippetDefinition|LeafExtension
    {
        return match ($frame->kind) {
            Frame::PARAGRAPH, Frame::ATTR_PARAGRAPH => new Paragraph(
                children: $children,
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
                role: $frame->role,
            ),
            Frame::HEADING => new Heading(
                children: $children,
                level: $frame->level,
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::TERM => new DefinitionTerm(
                children: $children,
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::SNIPPET_DEF => new SnippetDefinition(
                name: Utf8::repairIfNeeded($frame->value),
                children: $children,
                attrs: $this->snippetAttrs($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::LEAF_EXTENSION => new LeafExtension(
                name: Utf8::repairIfNeeded($frame->value),
                children: $children,
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            default => throw new LogicException('Frame kind cannot close as a typed inline parent'),
        };
    }

    private function snippetAttrs(Frame $frame): ?SnippetDefinitionAttrs
    {
        $attrs = $frame->attrs;
        if ($attrs === null || ($attrs->classes === [] && $attrs->pairs === [])) {
            return null;
        }
        $classes = array_map(Utf8::repairIfNeeded(...), $attrs->classes);
        $pairs = [];
        foreach ($attrs->pairs as [$key, $value]) {
            $pairs[] = [Utf8::repairIfNeeded($key), Utf8::repairIfNeeded($value)];
        }

        return new SnippetDefinitionAttrs($classes === [] ? null : $classes, $pairs === [] ? null : $pairs);
    }

    private function lineBlock(Frame $frame): LineBlock
    {
        if ($frame->lazyLineComments !== []) {
            throw new LogicException('Lazy line comments need typed closure');
        }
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
                $children[] = $this->create($comments[$commentIndex++]);
            }
            $children[] = $this->line($start, $frame->spans[$at + 1]);
        }
        while (isset($comments[$commentIndex])) {
            $children[] = $this->create($comments[$commentIndex++]);
        }

        return new LineBlock(
            children: $children,
            attrs: $this->attributes($frame),
            pos: $this->position($frame),
            lang: $frame->attrs?->lang,
        );
    }

    private function line(int $start, int $end): Line
    {
        if ($end <= $start) {
            return new Line([]);
        }
        $content = new Frame(Frame::PARAGRAPH, $start);
        $content->spans = [$start, $end];

        return new Line(
            children: $this->plainInline($content),
            pos: $this->positions?->typedPosition($start, $end),
        );
    }

    public function withCaption(Node $target, Frame $caption, Frame $frame): Node
    {
        $start = $caption->spans[0] ?? null;
        if ($start === null) {
            throw new LogicException('Caption content is missing');
        }
        $content = new Frame(Frame::PARAGRAPH, $start);
        $content->spans = $caption->spans;
        $paragraph = new Paragraph(
            children: $this->plainInline($content),
            pos: $this->positions?->typedPosition($start, $caption->end),
        );
        $closed = new Caption(
            children: [$paragraph],
            pos: $this->position($caption),
        );
        $position = $this->positions?->typedPosition($frame->start, $caption->end);

        return match (true) {
            $target instanceof CodeBlock => $target->withCaption($closed)->withPos($position),
            $target instanceof FigureGroup => $target->withCaption($closed)->withPos($position),
            $target instanceof IncludeNode => $target->withCaption($closed)->withPos($position),
            $target instanceof Paragraph => $target->withCaption($closed)->withPos($position),
            $target instanceof Table => $target->withCaption($closed)->withPos($position),
            default => throw new LogicException('Typed caption target is unsupported'),
        };
    }

    /**
     * The no-token inline case closes directly to a readonly text node.
     *
     * @throws \LogicException
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function plainInline(Frame $frame): array
    {
        if (count($frame->spans) !== 2) {
            return $this->plainMultiline($frame);
        }
        [$start, $end] = $frame->spans;
        $raw = substr($this->source, $start, max(0, $end - $start));
        $value = Content::trimEnd($raw);
        if ($value === '') {
            return [];
        }
        $atom = $this->inlineAtom($value, $start);
        if ($atom !== null) {
            return [$atom];
        }
        if (strcspn($value, Scanner::SPECIALS) !== strlen($value) || Finisher::replaces($value)) {
            throw new LogicException('Tokenized inline closure is not implemented');
        }

        return [
            new Text(
                Utf8::repairIfNeeded($value),
                pos: $this->positions?->typedPosition($start, $start + strlen($value)),
            ),
        ];
    }

    /**
     * @throws \LogicException
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function plainMultiline(Frame $frame): array
    {
        $spans = $frame->spans;
        $count = count($spans);
        if ($count < 4 || $count % 2 !== 0) {
            throw new LogicException('Inline spans are invalid');
        }
        $children = [];
        $previousEnd = null;
        for ($at = 0; $at < $count; $at += 2) {
            $start = $spans[$at];
            $end = $spans[$at + 1];
            $line = new Frame(Frame::PARAGRAPH, $start);
            $line->spans = [$start, $end];
            $inlines = $this->plainInline($line);
            if ($inlines === []) {
                throw new LogicException('Empty multiline inline closure needs pairing');
            }
            if ($previousEnd !== null) {
                $children[] = new SoftBreak(pos: $this->positions?->typedPosition($previousEnd, $start));
            }
            array_push($children, ...$inlines);
            $raw = substr($this->source, $start, max(0, $end - $start));
            $previousEnd = $start + strlen(Content::trimEnd($raw));
        }

        return $children;
    }

    private function inlineAtom(string $value, int $start): ?InlineContent
    {
        $length = strlen($value);
        if ($length < 3 || $value[0] !== $value[-1]) {
            return null;
        }
        $mark = $value[0];
        $inner = substr($value, 1, -1);
        $end = $start + $length;
        if ($mark === '`' && strcspn($inner, "`\r\n") === strlen($inner)) {
            return new Code(Utf8::repairIfNeeded($inner), pos: $this->positions?->typedPosition($start, $end));
        }
        if (
            ($mark !== '*' && $mark !== '/') || !ctype_alnum($inner[0]) || !ctype_alnum($inner[-1])
            || strcspn($inner, Scanner::SPECIALS . Tables::SMART_TRIGGERS) !== strlen($inner)
        ) {
            return null;
        }
        $child = new Text(Utf8::repairIfNeeded($inner), pos: $this->positions?->typedPosition($start + 1, $end - 1));

        return $mark === '*'
            ? new Strong([$child], pos: $this->positions?->typedPosition($start, $end))
            : new Emphasis([$child], pos: $this->positions?->typedPosition($start, $end));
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
            Frame::QUOTE => new BlockQuote(
                children: $this->blockChildren($children),
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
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
                task: $frame->task === null ? null : new ListItemTask($frame->task),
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
     * Close a basic fenced container after its children have become readonly.
     *
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param list<\MarkupCarve\Carve\Ast\Node> $children
     *
     * @throws \LogicException
     */
    private function div(Frame $frame, array $children): Node
    {
        if ($frame->title !== null) {
            throw new LogicException('Fenced titles need typed inline closure');
        }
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

        return match (NodeType::tryFrom($frame->node)) {
            NodeType::Div => new Div(
                children: $blocks,
                groupLabel: $frame->label === null ? null : Utf8::repairIfNeeded($frame->label),
                attrs: $attrs->finishTyped(),
                pos: $this->position($frame),
                lang: $attrs->lang,
            ),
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
                kind: $frame->divKind,
                groupLabel: $frame->label === null ? null : Utf8::repairIfNeeded($frame->label),
                attrs: $attrs->finishTyped(),
                pos: $this->position($frame),
                lang: $attrs->lang,
            ),
            NodeType::Directive => new Directive(
                children: $blocks,
                kind: $frame->divKind,
                groupLabel: $frame->label === null ? null : Utf8::repairIfNeeded($frame->label),
                attrs: $attrs->finishTyped(),
                pos: $this->position($frame),
                lang: $attrs->lang,
            ),
            default => throw new LogicException('Fenced container needs typed closure'),
        };
    }

    /**
     * List children are list items, which are nodes outside the block-content union.
     *
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param list<\MarkupCarve\Carve\Ast\Node> $children
     *
     * @throws \LogicException
     */
    private function listNode(Frame $frame, array $children): ListNode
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
        $typed = $marker->ordered
            ? new ListNodeMarkerOrdered('ordered', $marker->style, $marker->delimiter, $value === 1 ? null : $value)
            : new ListNodeMarkerBullet('bullet', $marker->char);

        return new ListNode(
            children: $children,
            marker: $typed,
            spacing: $frame->loose ? 'loose' : 'tight',
            attrs: $this->attributes($frame),
            pos: $this->position($frame),
            lang: $frame->attrs?->lang,
        );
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

    private function code(Frame $frame): RawBlock|CodeBlock
    {
        if ($frame->delimited !== '') {
            throw new LogicException('Delimited tables need a typed closure path');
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

    private function attributes(Frame $frame): ?Attributes
    {
        return $frame->attrs?->finishTyped();
    }

    private function position(Frame $frame): ?Position
    {
        return $this->positions?->typedPosition($frame->start, $frame->end);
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
