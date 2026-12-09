<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use LogicException;
use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Enum\SmartPunctuationKind;
use MarkupCarve\Carve\Ast\Enum\SnippetMode;
use MarkupCarve\Carve\Ast\Enum\TargetKind;
use MarkupCarve\Carve\Ast\Enum\XrefDisplay;
use MarkupCarve\Carve\Ast\Enum\XrefNamespace;
use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\CriticComment;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LiteralInline;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Mention;
use MarkupCarve\Carve\Ast\Generated\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Generated\RawInline;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\SmartPunctuation;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\Generated\Strike;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Subscript;
use MarkupCarve\Carve\Ast\Generated\Superscript;
use MarkupCarve\Carve\Ast\Generated\Symbol;
use MarkupCarve\Carve\Ast\Generated\Tag;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\Underline;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\ClaimScope;
use MarkupCarve\Carve\Block\TypedPositions;
use MarkupCarve\Carve\Diagnostics\TypedFindings;
use MarkupCarve\Carve\Layout\LayoutFacts;
use MarkupCarve\Carve\Node;

/**
 * Closes the inline builders of one content into generated readonly nodes once pairing has finished.
 *
 * The scanner and finisher still pair on mutable builders; nothing outside the content being closed is copied.
 *
 * The fields the scanner and finisher set on each builder kind; a missing required field is a parser bug.
 *
 * @phpstan-type TextFields array{value: string, lang?: string, attrs?: \MarkupCarve\Carve\Attrs}
 * @phpstan-type LeafFields array{value: string, lang?: string, format: string, display: bool, number?: int,
 *     numberPrefix?: string, form: string}
 * @phpstan-type LinkFields array{href?: string, src?: string, alt?: string, decorative?: bool, tooltip?: string,
 *     targetKind?: string, key?: string, namespace?: string, lang?: string, refForm?: string}
 * @phpstan-type ReferenceFields array{key: string, namespace: string, href?: string, display?: string, number?: int,
 *     name: string, lang?: string}
 * @phpstan-type NamedFields array{key: string, namespace: string, expansion?: string, href: string, text?: string,
 *     target: string, kind: string, label?: string, source: string, glyph: string, name: string, mode: string, n?: int,
 *     lang?: string}
 *
 * @internal
 */
final class TypedInlineFreezer
{
    /**
     * Set in a parse that writes positions only inside claimable nodes; read inline, as this runs once per node.
     */
    private ?ClaimScope $scope;

    public function __construct(
        private ?TypedPositions $positions,
        private ?TypedFindings $findings = null,
        private ?LayoutFacts $layout = null,
    ) {
        $this->scope = $positions?->scope;
    }

    /**
     * @param array<\MarkupCarve\Carve\Node|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function freezeAll(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $out[] = $this->freezeTop($node);
        }

        return $out;
    }

    /**
     * Like `freezeAll()`, but empties the list as it goes: each builder is released once its node exists, so a long
     * content never holds both forms in full.
     *
     * @param array<\MarkupCarve\Carve\Node|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function drain(array &$nodes): array
    {
        $out = [];
        foreach (array_keys($nodes) as $at) {
            $node = $nodes[$at];
            unset($nodes[$at]);
            $out[] = $this->freezeTop($node);
        }

        return $out;
    }

    /**
     * Drains a content into a copy that stands in no source: no authored id or layout fact is recorded for it.
     *
     * @param array<\MarkupCarve\Carve\Node|\MarkupCarve\Carve\Ast\InlineContent> $nodes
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

    /**
     * A text a content holds as its only run, without a scanner node (`TypedInlineFactory::plainText()`).
     */
    public function plainText(string $value, int $start, int $end): Text
    {
        return new Text(
            $value,
            null,
            null,
            $this->positions === null || $this->scope?->depth === 0 ? null : $this->positions->typedPosition($start, $end),
        );
    }

    private function freezeTop(Node|InlineContent $node): InlineContent
    {
        if (!$node instanceof Node) {
            // Built readonly by the scanner (`TypedTexts`).
            return $node;
        }
        // Plain text, most of any content, closes here without a call.
        if ($node->kind !== NodeType::Text || isset($node->f['attrs'])) {
            return $this->freeze($node);
        }
        /** @var TextFields $f */
        $f = $node->f;

        return new Text(
            $f['value'],
            null,
            null,
            $node->start < 0 || $this->positions === null || $this->scope?->depth === 0
                ? null : $this->positions->typedPosition($node->start, $node->end),
            null,
            null,
            null,
            $f['lang'] ?? null,
        );
    }

    /**
     * Builders are read field by field without helpers: this runs once per inline node of the document.
     */
    public function freeze(Node $node): InlineContent
    {
        /** @var TextFields $f */
        $f = $node->f;
        $pos = $node->start < 0 || $this->positions === null || $this->scope?->depth === 0
            ? null : $this->positions->typedPosition($node->start, $node->end);
        if ($node->kind === NodeType::Text && !isset($f['attrs'])) {
            // Positional: named arguments that skip defaults take a slower call path, once per text node.
            return new Text($f['value'], null, null, $pos, null, null, null, $f['lang'] ?? null);
        }
        $attrs = isset($f['attrs']) ? $this->attrs($f['attrs']) : null;
        $closed = $this->closed($node, $attrs, $pos);
        $refEnd = $node->layout['refEnd'] ?? null;
        if (is_int($refEnd) && $node->kind !== null) {
            // C2-L-049: where the reference of a link or image closes.
            $this->layout?->add($node->kind, $node->start, $node->end, ['refEnd' => $refEnd]);
        }
        if ($attrs?->id !== null && $closed instanceof AstNode) {
            $this->findings?->authoredNode($closed, $f['attrs'], $node->start, $node->end);
        }

        return $closed;
    }

    private function closed(Node $node, ?Attributes $attrs, ?Position $pos): InlineContent
    {
        // The dispatches here match the type string: a match on enum cases compares them one by one.
        return match ($node->type) {
            'text' => $this->text($node, $attrs, $pos),
            'soft_break' => new SoftBreak(null, null, $pos),
            'hard_break' => new HardBreak(attrs: $attrs, pos: $pos),
            'non_breaking_space' => new NonBreakingSpace(attrs: $attrs, pos: $pos),
            'emphasis', 'strong', 'underline', 'strike', 'highlight',
            'superscript', 'subscript', 'insert', 'delete',
            'span', 'small_caps' => $this->wrapper($node, $attrs, $pos),
            'code', 'literal_inline', 'critic_comment', 'raw_inline', 'math',
            'comment' => $this->leaf($node, $attrs, $pos),
            'link' => $this->link($node, $attrs, $pos),
            'image' => $this->image($node, $attrs, $pos),
            default => $this->reference($node, $attrs, $pos),
        };
    }

    private function text(Node $node, ?Attributes $attrs, ?Position $pos): Text
    {
        /** @var TextFields $f */
        $f = $node->f;

        return new Text($f['value'], attrs: $attrs, pos: $pos, lang: $f['lang'] ?? null);
    }

    private function wrapper(Node $node, ?Attributes $attrs, ?Position $pos): InlineContent
    {
        $children = $this->freezeAll($node->children ?? []);
        /** @var TextFields $f */
        $f = $node->f;
        $lang = $f['lang'] ?? null;

        return match ($node->type) {
            'emphasis' => new Emphasis($children, $attrs, null, $pos, null, null, null, $lang),
            'strong' => new Strong($children, $attrs, null, $pos, null, null, null, $lang),
            'underline' => new Underline($children, $attrs, null, $pos, null, null, null, $lang),
            'strike' => new Strike($children, $attrs, null, $pos, null, null, null, $lang),
            'highlight' => new Highlight($children, $attrs, null, $pos, null, null, null, $lang),
            'superscript' => new Superscript($children, $attrs, null, $pos, null, null, null, $lang),
            'subscript' => new Subscript($children, $attrs, null, $pos, null, null, null, $lang),
            'insert' => new Insert($children, $attrs, null, $pos, null, null, null, $lang),
            'delete' => new Delete($children, $attrs, null, $pos, null, null, null, $lang),
            'small_caps' => new SmallCaps($children, $attrs, null, $pos, null, null, null, $lang),
            default => new Span($children, $attrs, null, $pos, null, null, null, $lang),
        };
    }

    private function leaf(Node $node, ?Attributes $attrs, ?Position $pos): InlineContent
    {
        /** @var LeafFields $f */
        $f = $node->f;
        $lang = $f['lang'] ?? null;

        return match ($node->type) {
            'code' => new Code($f['value'], attrs: $attrs, pos: $pos, lang: $lang),
            'literal_inline' => new LiteralInline($f['value'], attrs: $attrs, pos: $pos, lang: $lang),
            'critic_comment' => new CriticComment($f['value'], attrs: $attrs, pos: $pos, lang: $lang),
            'raw_inline' => new RawInline($f['format'], $f['value'], attrs: $attrs, pos: $pos, lang: $lang),
            'math' => new Math(
                $f['display'] === true,
                $f['value'],
                number: $f['number'] ?? null,
                numberPrefix: $f['numberPrefix'] ?? null,
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            default => new Comment(CommentForm::from($f['form']), $f['value'], pos: $pos),
        };
    }

    private function reference(Node $node, ?Attributes $attrs, ?Position $pos): InlineContent
    {
        /** @var ReferenceFields $f */
        $f = $node->f;
        $lang = $f['lang'] ?? null;

        return match ($node->type) {
            'xref' => new Xref(
                $f['key'],
                XrefNamespace::from($f['namespace']),
                href: $f['href'] ?? null,
                display: isset($f['display']) ? XrefDisplay::from($f['display']) : null,
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            'symbol' => new Symbol($f['name'], attrs: $attrs, pos: $pos, lang: $lang),
            'tag' => new Tag($f['name'], attrs: $attrs, pos: $pos, lang: $lang),
            'footnote_ref' => new FootnoteRef($f['key'], $f['namespace'], $f['number'] ?? null, $attrs, pos: $pos, lang: $lang),
            'inline_footnote' => new InlineFootnote(
                $this->freezeAll($node->children ?? []),
                number: $f['number'] ?? null,
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            default => $this->named($node, $attrs, $pos),
        };
    }

    private function link(Node $node, ?Attributes $attrs, ?Position $pos): Link
    {
        /** @var LinkFields $f */
        $f = $node->f;
        $lang = $f['lang'] ?? null;

        return new Link(
            $this->freezeAll($node->children ?? []),
            href: $f['href'] ?? null,
            tooltip: $f['tooltip'] ?? null,
            targetKind: isset($f['targetKind']) ? TargetKind::from($f['targetKind']) : null,
            key: $f['key'] ?? null,
            namespace: $f['namespace'] ?? null,
            attrs: $attrs,
            pos: $pos,
            lang: $lang,
            refForm: isset($f['refForm']) ? RefForm::from($f['refForm']) : null,
        );
    }

    private function image(Node $node, ?Attributes $attrs, ?Position $pos): Image
    {
        /** @var LinkFields $f */
        $f = $node->f;
        $lang = $f['lang'] ?? null;

        return new Image(
            src: $f['src'] ?? null,
            alt: $f['alt'] ?? null,
            decorative: $f['decorative'] ?? null,
            tooltip: $f['tooltip'] ?? null,
            targetKind: isset($f['targetKind']) ? TargetKind::from($f['targetKind']) : null,
            key: $f['key'] ?? null,
            namespace: $f['namespace'] ?? null,
            refForm: isset($f['refForm']) ? RefForm::from($f['refForm']) : null,
            attrs: $attrs,
            pos: $pos,
            lang: $lang,
        );
    }

    private function named(Node $node, ?Attributes $attrs, ?Position $pos): InlineContent
    {
        /** @var NamedFields $f */
        $f = $node->f;
        $lang = $f['lang'] ?? null;

        return match ($node->type) {
            'abbreviation' => new Abbreviation(
                $f['key'],
                $f['namespace'],
                expansion: $f['expansion'] ?? null,
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            'autolink' => new Autolink($f['href'], text: $f['text'] ?? null, attrs: $attrs, pos: $pos, lang: $lang),
            'mention' => new Mention($f['target'], $f['kind'], label: $f['label'] ?? null, attrs: $attrs, pos: $pos, lang: $lang),
            'smart_punctuation' => new SmartPunctuation(
                SmartPunctuationKind::from($f['kind']),
                $f['source'],
                $f['glyph'],
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            'snippet_use' => new SnippetUse($f['name'], SnippetMode::from($f['mode']), pos: $pos),
            'caption_number' => new CaptionNumber($f['n'] ?? null, attrs: $attrs, pos: $pos, lang: $lang),
            'inline_extension' => $this->extension($node, $f['name'], $attrs, $pos, $lang),
            default => throw new LogicException('Typed inline closure is not implemented for ' . $node->type),
        };
    }

    /**
     * An extension a claim transform may be handed closes its subtree with positions (`ClaimScope`).
     */
    private function extension(Node $node, string $name, ?Attributes $attrs, ?Position $pos, ?string $lang): InlineExtension
    {
        $scope = $this->scope;
        if ($scope === null || !$scope->claimsInline($name)) {
            return new InlineExtension($this->freezeAll($node->children ?? []), $name, attrs: $attrs, pos: $pos, lang: $lang);
        }
        $scope->depth++;
        try {
            return new InlineExtension(
                $this->freezeAll($node->children ?? []),
                $name,
                attrs: $attrs,
                pos: $node->start < 0 ? null : $this->positions?->typedPosition($node->start, $node->end),
                lang: $lang,
            );
        } finally {
            $scope->depth--;
        }
    }

    private function attrs(Attrs $attrs): ?Attributes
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
