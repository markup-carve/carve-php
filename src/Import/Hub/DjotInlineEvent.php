<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * The inline events of djot.js.
 *
 * @internal
 */
enum DjotInlineEvent
{
    case Text;
    case OpenMarker;
    case ImageMarker;
    case SoftBreak;
    case HardBreak;
    case NonBreakingSpace;
    case Symbol;
    case NoteReference;
    case Verbatim;
    case InlineMath;
    case DisplayMath;
    case RawInline;
    case Autolink;
    case Attributes;
    case Ellipsis;
    case EnDash;
    case EmDash;
    case LeftSingleQuote;
    case RightSingleQuote;
    case LeftDoubleQuote;
    case RightDoubleQuote;
    case PairOpen;
    case PairClose;
    case SpanOpen;
    case SpanClose;
    case LinkOpen;
    case ImageOpen;
    case LabelClose;
    case DestinationOpen;
    case DestinationClose;
    case ReferenceOpen;
    case ReferenceClose;

    /**
     * The character smart punctuation is written as, null for any other event.
     */
    public function glyph(): ?string
    {
        return match ($this) {
            self::Ellipsis => "\u{2026}",
            self::EnDash => "\u{2013}",
            self::EmDash => "\u{2014}",
            self::LeftSingleQuote => "\u{2018}",
            self::RightSingleQuote => "\u{2019}",
            self::LeftDoubleQuote => "\u{201C}",
            self::RightDoubleQuote => "\u{201D}",
            default => null,
        };
    }

    /**
     * The text smart punctuation stands for in a reference key or an image alternative.
     */
    public function source(): string
    {
        return match ($this) {
            self::Ellipsis => '...',
            self::EnDash => '--',
            self::EmDash => '---',
            self::LeftSingleQuote, self::RightSingleQuote => "'",
            self::LeftDoubleQuote, self::RightDoubleQuote => '"',
            default => '',
        };
    }
}
