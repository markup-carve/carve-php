<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use LogicException;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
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
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\RawBlock;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\ThematicBreak;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\ListItemTask;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\Ast\Value\Position;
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

    /**
     * The inline pass supplies the generated children before this block subtree closes.
     *
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     *
     * @throws \LogicException
     */
    public function inlineParent(Frame $frame, array $children): Paragraph|Heading|DefinitionTerm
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
            default => throw new LogicException('Frame kind cannot close as a typed inline parent'),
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
            throw new LogicException('Multiline inline closure is not implemented');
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
