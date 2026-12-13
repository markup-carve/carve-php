<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use LogicException;
use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Enum\SmartPunctuationKind;
use MarkupCarve\Carve\Ast\Enum\SnippetMode;
use MarkupCarve\Carve\Ast\Enum\XrefNamespace;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\ClaimScope;
use MarkupCarve\Carve\Block\TypedPositions;
use MarkupCarve\Carve\Diagnostics\TypedFindings;
use MarkupCarve\Carve\Layout\LayoutFacts;

/**
 * Closes scanned inline builders into readonly nodes, each once. In a parse without claim scope or byte repair the
 * finisher closes every node resolution never touches as soon as it is paired (`closesNow()`); the rest closes after
 * resolution (`drain()`).
 *
 * Builders are read field by field without helpers: this runs once per inline node of the document.
 *
 * @internal
 * @implements \MarkupCarve\Carve\Inline\InlineLeaves<\MarkupCarve\Carve\Ast\Node\Text|\MarkupCarve\Carve\Ast\Node\SoftBreak|\MarkupCarve\Carve\Ast\Node\HardBreak>
 */
final class InlineCloser implements InlineLeaves
{
    /**
     * The kinds resolution fills in or a claim may number: they stay builders until resolution has run.
     *
     * @var array<string, true>
     */
    private const RESOLVED = [
        'xref' => true,
        'footnote_ref' => true,
        'inline_footnote' => true,
        'abbreviation' => true,
        'caption_number' => true,
    ];

    /**
     * The builder types that take `$textPositions`.
     *
     * @var array<string, true>
     */
    private const TEXT_TYPES = ['text' => true, 'soft_break' => true];

    /**
     * Set in a parse that writes positions only inside claimable nodes; read inline, as this runs once per node.
     */
    private ?ClaimScope $scope;

    /**
     * `$positions` where inline texts and soft breaks take positions (`TypedPositions::$texts`), null elsewhere.
     */
    private ?TypedPositions $textPositions;

    public function __construct(
        private ?TypedPositions $positions,
        private ?TypedFindings $findings = null,
        private ?LayoutFacts $layout = null,
    ) {
        $this->scope = $positions?->scope;
        $this->textPositions = $positions?->texts === true ? $positions : null;
    }

    /**
     * Whether the finisher may close nodes as it pairs them: no claim scope decides positions later.
     */
    public function direct(): bool
    {
        return $this->scope === null;
    }

    /**
     * @param string $value
     * @param int $start Source offset, or -1 for a text with no position (C2-A-158).
     * @param int $end
     */
    public function text(string $value, int $start, int $end): Text
    {
        // Positional, and the position inline: this runs once per text of the document.
        return new Text($value, null, null, $start < 0 || $this->textPositions === null || $this->scope?->depth === 0
            ? null : $this->textPositions->typedPosition($start, $end));
    }

    public function lineBreak(bool $hard, int $start, int $end): SoftBreak|HardBreak
    {
        if ($hard) {
            return new HardBreak(null, null, $this->position($start, $end));
        }

        $positions = $start < 0 ? null : $this->textPositions;

        return new SoftBreak(null, null, $positions?->typedPosition($start, $end));
    }

    /**
     * The readonly node of a builder whose children are all closed, when resolution has nothing to fill in and it
     * carries no attributes; null otherwise.
     *
     * @param \MarkupCarve\Carve\Inline\InlineBuilder $node
     * @param list<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent>|null $children
     */
    public function closesNow(InlineBuilder $node, ?array $children): ?InlineContent
    {
        if ($node->attrs !== null || isset(self::RESOLVED[$node->type]) || $node->key !== null) {
            return null;
        }
        $closed = [];
        foreach ($children ?? [] as $child) {
            if ($child instanceof InlineBuilder) {
                return null;
            }
            $closed[] = $child;
        }

        $positions = isset(self::TEXT_TYPES[$node->type]) ? $this->textPositions : $this->positions;
        $pos = $node->start < 0 || $positions === null ? null : $positions->typedPosition($node->start, $node->end);

        return $this->closed($node, null, $pos, $closed);
    }

    /**
     * A cell's single code span (`InlineRunner::singleToken()`), as `closesNow()` closes it.
     */
    public function code(string $value, int $start, int $end): Code
    {
        return new Code($value, null, null, $this->position($start, $end));
    }

    /**
     * Formatting around one plain text (`InlineRunner::singleToken()`, `Scanner::closedPair()`): the text closes first,
     * as in `closesNow()`.
     */
    public function wrapped(bool $strong, string $value, int $start, int $end, int $textStart, int $textEnd): Strong|Emphasis
    {
        $children = [$this->text($value, $textStart, $textEnd)];
        $pos = $this->position($start, $end);

        return $strong ? new Strong($children, null, null, $pos) : new Emphasis($children, null, null, $pos);
    }

    /**
     * @param array<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function closeAll(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $out[] = $node instanceof InlineBuilder ? $this->close($node) : $node;
        }

        return $out;
    }

    /**
     * Like `closeAll()`, but empties the list as it goes: each builder is released once its node exists, so a long
     * content never holds both forms in full.
     *
     * @param array<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function drain(array &$nodes): array
    {
        $out = [];
        foreach (array_keys($nodes) as $at) {
            $node = $nodes[$at];
            unset($nodes[$at]);
            $out[] = $node instanceof InlineBuilder ? $this->close($node) : $node;
        }

        return $out;
    }

    /**
     * Drains a content into a copy that stands in no source: no authored id or layout fact is recorded for it.
     *
     * @param array<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function drainCopy(array &$nodes): array
    {
        [$findings, $layout] = [$this->findings, $this->layout];
        [$this->findings, $this->layout] = [null, null];
        try {
            return $this->drain($nodes);
        } finally {
            [$this->findings, $this->layout] = [$findings, $layout];
        }
    }

    public function close(InlineBuilder $node): InlineContent
    {
        $text = $node->kind === NodeType::Text && $node->attrs === null;
        $positions = $text ? $this->textPositions : $this->positions;
        $pos = $node->start < 0 || $positions === null || $this->scope?->depth === 0
            ? null : $positions->typedPosition($node->start, $node->end);
        if ($text) {
            // Positional: named arguments that skip defaults take a slower call path, once per text node.
            return new Text((string)$node->value, null, null, $pos, null, null, null, $node->lang);
        }
        $source = $node->attrs;
        $attrs = $source === null ? null : $this->attributes($source);
        $closed = $this->closed($node, $attrs, $pos);
        if ($node->refEnd >= 0) {
            // C2-L-049: where the reference of a link or image closes.
            $this->layout?->add($node->kind, $node->start, $node->end, ['refEnd' => $node->refEnd]);
        }
        if ($source !== null && $attrs?->id !== null && $closed instanceof AstNode) {
            $this->findings?->authoredNode($closed, $source, $node->start, $node->end);
        }

        return $closed;
    }

    /**
     * @param array<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent>|null $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function children(?array $nodes): array
    {
        return $nodes === null ? [] : $this->closeAll($nodes);
    }

    /**
     * @param \MarkupCarve\Carve\Inline\InlineBuilder $node
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param \MarkupCarve\Carve\Ast\Value\Position|null $pos
     * @param list<\MarkupCarve\Carve\Ast\InlineContent>|null $children Already closed, or null to close the builder's.
     */
    private function closed(InlineBuilder $node, ?Attributes $attrs, ?Position $pos, ?array $children = null): InlineContent
    {
        // The dispatches here match the type string: a match on enum cases compares them one by one.
        return match ($node->type) {
            'text' => new Text((string)$node->value, attrs: $attrs, pos: $pos, lang: $node->lang),
            'soft_break' => new SoftBreak(null, null, $pos),
            'hard_break' => new HardBreak($attrs, null, $pos),
            'non_breaking_space' => new NonBreakingSpace($attrs, null, $pos),
            'emphasis', 'strong', 'underline', 'strike', 'highlight',
            'superscript', 'subscript', 'insert', 'delete',
            'span', 'small_caps' => $this->wrapper($node, $attrs, $pos, $children ?? $this->children($node->children)),
            'code', 'literal_inline', 'critic_comment', 'raw_inline', 'math',
            'comment' => $this->leaf($node, $attrs, $pos),
            'link' => $this->link($node, $attrs, $pos, $children ?? $this->children($node->children)),
            'image' => $this->image($node, $attrs, $pos),
            default => $this->reference($node, $attrs, $pos, $children),
        };
    }

    /**
     * @param \MarkupCarve\Carve\Inline\InlineBuilder $node
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param \MarkupCarve\Carve\Ast\Value\Position|null $pos
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     */
    private function wrapper(InlineBuilder $node, ?Attributes $attrs, ?Position $pos, array $children): InlineContent
    {
        $lang = $node->lang;

        return match ($node->kind) {
            NodeType::Emphasis => new Emphasis($children, $attrs, null, $pos, null, null, null, $lang),
            NodeType::Strong => new Strong($children, $attrs, null, $pos, null, null, null, $lang),
            NodeType::Underline => new Underline($children, $attrs, null, $pos, null, null, null, $lang),
            NodeType::Strike => new Strike($children, $attrs, null, $pos, null, null, null, $lang),
            NodeType::Highlight => new Highlight($children, $attrs, null, $pos, null, null, null, $lang),
            NodeType::Superscript => new Superscript($children, $attrs, null, $pos, null, null, null, $lang),
            NodeType::Subscript => new Subscript($children, $attrs, null, $pos, null, null, null, $lang),
            NodeType::Insert => new Insert($children, $attrs, null, $pos, null, null, null, $lang),
            NodeType::Delete => new Delete($children, $attrs, null, $pos, null, null, null, $lang),
            NodeType::SmallCaps => new SmallCaps($children, $attrs, null, $pos, null, null, null, $lang),
            default => new Span($children, $attrs, null, $pos, null, null, null, $lang),
        };
    }

    private function leaf(InlineBuilder $node, ?Attributes $attrs, ?Position $pos): InlineContent
    {
        $value = (string)$node->value;
        $lang = $node->lang;

        // Positional: named arguments that skip defaults take a slower call path.
        return match ($node->kind) {
            NodeType::Code => new Code($value, $attrs, null, $pos, null, null, null, $lang),
            NodeType::LiteralInline => new LiteralInline($value, $attrs, null, $pos, null, null, null, $lang),
            NodeType::CriticComment => new CriticComment($value, $attrs, null, $pos, null, null, null, $lang),
            NodeType::RawInline => new RawInline((string)$node->variant, $value, $attrs, null, $pos, null, null, null, $lang),
            NodeType::Math => new Math($node->display, $value, null, null, $attrs, null, $pos, null, null, null, $lang),
            default => new Comment(CommentForm::from((string)$node->variant), $value, null, null, $pos),
        };
    }

    /**
     * @param \MarkupCarve\Carve\Inline\InlineBuilder $node
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param \MarkupCarve\Carve\Ast\Value\Position|null $pos
     * @param list<\MarkupCarve\Carve\Ast\InlineContent>|null $children
     */
    private function reference(InlineBuilder $node, ?Attributes $attrs, ?Position $pos, ?array $children): InlineContent
    {
        $lang = $node->lang;

        return match ($node->kind) {
            NodeType::Xref => new Xref(
                (string)$node->key,
                XrefNamespace::from((string)$node->namespace),
                href: $node->href,
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            NodeType::Symbol => new Symbol((string)$node->name, attrs: $attrs, pos: $pos, lang: $lang),
            NodeType::Tag => new Tag((string)$node->name, attrs: $attrs, pos: $pos, lang: $lang),
            NodeType::FootnoteRef => new FootnoteRef(
                (string)$node->key,
                (string)$node->namespace,
                $node->number,
                $attrs,
                pos: $pos,
                lang: $lang,
            ),
            NodeType::InlineFootnote => new InlineFootnote(
                $this->children($node->children),
                number: $node->number,
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            default => $this->named($node, $attrs, $pos, $children),
        };
    }

    /**
     * @param \MarkupCarve\Carve\Inline\InlineBuilder $node
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param \MarkupCarve\Carve\Ast\Value\Position|null $pos
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     */
    private function link(InlineBuilder $node, ?Attributes $attrs, ?Position $pos, array $children): Link
    {
        $refForm = $node->refForm === null ? null : RefForm::from($node->refForm);

        return new Link(
            $children,
            $node->href,
            $node->tooltip,
            null,
            $node->key,
            $node->namespace,
            $attrs,
            null,
            $pos,
            null,
            null,
            null,
            $node->lang,
            $refForm,
        );
    }

    private function image(InlineBuilder $node, ?Attributes $attrs, ?Position $pos): Image
    {
        return new Image(
            src: $node->href,
            alt: $node->alt,
            tooltip: $node->tooltip,
            key: $node->key,
            namespace: $node->namespace,
            refForm: $node->refForm === null ? null : RefForm::from($node->refForm),
            attrs: $attrs,
            pos: $pos,
            lang: $node->lang,
        );
    }

    /**
     * @param \MarkupCarve\Carve\Inline\InlineBuilder $node
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param \MarkupCarve\Carve\Ast\Value\Position|null $pos
     * @param list<\MarkupCarve\Carve\Ast\InlineContent>|null $children
     *
     * @throws \LogicException
     */
    private function named(InlineBuilder $node, ?Attributes $attrs, ?Position $pos, ?array $children): InlineContent
    {
        $lang = $node->lang;

        return match ($node->kind) {
            NodeType::Abbreviation => new Abbreviation(
                (string)$node->key,
                (string)$node->namespace,
                expansion: $node->text,
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            NodeType::Autolink => new Autolink((string)$node->href, $node->text, $attrs, null, $pos, null, null, null, $lang),
            NodeType::Mention => new Mention(
                (string)$node->name,
                (string)$node->variant,
                null,
                $attrs,
                null,
                $pos,
                null,
                null,
                null,
                $lang,
            ),
            NodeType::SmartPunctuation => new SmartPunctuation(
                SmartPunctuationKind::from((string)$node->variant),
                (string)$node->value,
                (string)$node->text,
                $attrs,
                null,
                $pos,
                null,
                null,
                null,
                $lang,
            ),
            NodeType::SnippetUse => new SnippetUse((string)$node->name, SnippetMode::from((string)$node->variant), pos: $pos),
            NodeType::CaptionNumber => new CaptionNumber($node->number, attrs: $attrs, pos: $pos, lang: $lang),
            NodeType::InlineExtension => $this->extension($node, (string)$node->name, $attrs, $pos, $lang, $children),
            default => throw new LogicException('Typed inline closure is not implemented for ' . $node->type),
        };
    }

    /**
     * An extension a claim transform may be handed closes its subtree with positions (`ClaimScope`).
     */

    /**
     * @param \MarkupCarve\Carve\Inline\InlineBuilder $node
     * @param string $name
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param \MarkupCarve\Carve\Ast\Value\Position|null $pos
     * @param string|null $lang
     * @param list<\MarkupCarve\Carve\Ast\InlineContent>|null $children
     */
    private function extension(
        InlineBuilder $node,
        string $name,
        ?Attributes $attrs,
        ?Position $pos,
        ?string $lang,
        ?array $children,
    ): InlineExtension {
        $scope = $this->scope;
        if ($scope === null || !$scope->claimsInline($name)) {
            return new InlineExtension($children ?? $this->children($node->children), $name, attrs: $attrs, pos: $pos, lang: $lang);
        }
        $scope->depth++;
        try {
            return new InlineExtension(
                $this->children($node->children),
                $name,
                attrs: $attrs,
                pos: $node->start < 0 ? null : $this->positions?->typedPosition($node->start, $node->end),
                lang: $lang,
            );
        } finally {
            $scope->depth--;
        }
    }

    private function position(int $start, int $end): ?Position
    {
        return $start < 0 || $this->positions === null ? null : $this->positions->typedPosition($start, $end);
    }

    private function attributes(Attrs $attrs): ?Attributes
    {
        if ($attrs->id === null && $attrs->classes === [] && $attrs->pairs === []) {
            return null;
        }

        return new Attributes(
            id: $attrs->id,
            classes: $attrs->classes === [] ? null : array_values($attrs->classes),
            keyValues: $attrs->pairs === [] ? null : array_values($attrs->pairs),
        );
    }
}
