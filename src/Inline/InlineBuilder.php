<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Resolve\PlainText;

/**
 * One inline node while the scan pairs it: delimiters wrap it, attribute blocks attach to it and resolution fills in
 * its results. It closes once into its readonly node (`InlineCloser`); the engine parse converts it (`EngineInlines`).
 *
 * @internal
 */
final class InlineBuilder
{
    /**
     * The quote kinds, by their place in a glyph set.
     *
     * @var array<string, int>
     */
    private const QUOTE_AT = [
        'left_double_quote' => 0,
        'right_double_quote' => 1,
        'left_single_quote' => 2,
        'right_single_quote' => 3,
        'apostrophe' => 4,
    ];

    /**
     * @var list<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent>|null
     */
    public ?array $children = null;

    /**
     * Source offsets, or -1 for a node with no position (C2-A-158).
     */
    public int $start = -1;

    public int $end = -1;

    public ?Attrs $attrs = null;

    public ?string $lang = null;

    /**
     * The engine wire writes the language before the attributes unless the attributes came first.
     */
    public bool $langFirst = true;

    /**
     * The value of a text, code span, literal, critic comment, raw inline, math or comment; the source of a smart
     * punctuation node.
     */
    public ?string $value = null;

    /**
     * The one variant field of a kind: raw inline format, comment form, snippet use mode, mention or smart punctuation
     * kind.
     */
    public ?string $variant = null;

    /**
     * Math display.
     */
    public bool $display = false;

    /**
     * The target of a link or an autolink, the source of an image, the resolved target of a cross-reference.
     */
    public ?string $href = null;

    public ?string $alt = null;

    public ?string $tooltip = null;

    /**
     * Reference key: links, images, cross-references, footnote references, abbreviations.
     */
    public ?string $key = null;

    public ?string $namespace = null;

    public ?string $refForm = null;

    /**
     * C2-L-049: where the reference of a link or image closes, or -1.
     */
    public int $refEnd = -1;

    /**
     * Footnote number, or the number of a caption mark.
     */
    public ?int $number = null;

    /**
     * Symbol, tag, snippet use and extension name; mention target.
     */
    public ?string $name = null;

    /**
     * Abbreviation expansion, autolink text, smart punctuation glyph.
     */
    public ?string $text = null;

    public function __construct(public readonly NodeType $kind, public readonly string $type)
    {
    }

    /**
     * C2-H-143: the plain text of this node, as `PlainText::of()` gives it for engine nodes.
     *
     * @param array<string, string>|null $symbols Set for a caption key: a symbol gives the text the caption writes.
     * @param bool $source Smart punctuation writes its source.
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     */
    public function plainText(?array $symbols, bool $source, ?array $quotes): string
    {
        $text = $this->ownText();
        if ($text !== null) {
            return $text;
        }

        return match ($this->kind) {
            NodeType::SmartPunctuation => $source ? (string)$this->value : $this->glyphText($quotes),
            NodeType::Autolink => $this->text ?? (string)$this->href,
            NodeType::CaptionNumber => (string)$this->number,
            NodeType::Symbol => $this->symbolText($symbols),
            NodeType::InlineExtension => $this->name === 'index' ? '' : PlainText::of($this->children ?? [], $symbols, $source, $quotes),
            default => PlainText::of($this->children ?? [], $symbols, $source, $quotes),
        };
    }

    /**
     * C2-H-143: the fixed text of a node, or its one field behind a prefix; null for any other node.
     */
    private function ownText(): ?string
    {
        return match ($this->kind) {
            NodeType::Text, NodeType::Code, NodeType::LiteralInline, NodeType::Math => (string)$this->value,
            NodeType::Image => (string)$this->alt,
            NodeType::Abbreviation => (string)$this->key,
            NodeType::Mention => '@' . $this->name,
            NodeType::Tag => '#' . $this->name,
            NodeType::NonBreakingSpace => "\u{00A0}",
            NodeType::SoftBreak, NodeType::HardBreak => ' ',
            NodeType::FootnoteRef, NodeType::InlineFootnote, NodeType::Xref, NodeType::RawInline,
            NodeType::CriticComment, NodeType::Comment => '',
            default => null,
        };
    }

    /**
     * C2-X-075, C2-I-105: a quote or the apostrophe that carries the glyph of its kind takes that of `$quotes`.
     *
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     */
    private function glyphText(?array $quotes): string
    {
        $glyph = (string)$this->text;
        $at = self::QUOTE_AT[(string)$this->variant] ?? null;
        if ($quotes === null || $at === null || $glyph !== (Tables::SMART_GLYPHS[(string)$this->variant] ?? null)) {
            return $glyph;
        }

        return $quotes[$at];
    }

    /**
     * @param array<string, string>|null $symbols
     */
    private function symbolText(?array $symbols): string
    {
        $name = (string)$this->name;

        return $symbols === null ? '' : $symbols[$name] ?? ':' . $name . ':';
    }
}
