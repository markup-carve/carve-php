<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Inline\Delete;
use Djot\Node\Inline\Emphasis;
use Djot\Node\Inline\Highlight;
use Djot\Node\Inline\InlineNode;
use Djot\Node\Inline\Insert;
use Djot\Node\Inline\Strong;
use Djot\Node\Inline\Subscript;
use Djot\Node\Inline\Superscript;

/**
 * The characters djot.js matches in pairs.
 *
 * @internal
 */
enum DjotDelimiter: string
{
    case Subscript = '~';
    case Superscript = '^';
    case Emphasis = '_';
    case Strong = '*';
    case Insert = '+';
    case Highlight = '=';
    case Delete = '-';
    case SingleQuote = "'";
    case DoubleQuote = '"';

    /**
     * Whether the character pairs only beside a brace.
     */
    public function needsBrace(): bool
    {
        return $this === self::Insert || $this === self::Highlight || $this === self::Delete;
    }

    /**
     * What an unpaired delimiter is read as.
     */
    public function unpaired(bool $openMarker, bool $closeMarker): DjotInlineEvent
    {
        return match ($this) {
            self::SingleQuote => $openMarker ? DjotInlineEvent::LeftSingleQuote : DjotInlineEvent::RightSingleQuote,
            self::DoubleQuote => $closeMarker && !$openMarker ? DjotInlineEvent::RightDoubleQuote : DjotInlineEvent::LeftDoubleQuote,
            default => DjotInlineEvent::Text,
        };
    }

    /**
     * The container of a pair, null for quotes, which only write their marks around the content.
     */
    public function container(): ?InlineNode
    {
        return match ($this) {
            self::Subscript => new Subscript(),
            self::Superscript => new Superscript(),
            self::Emphasis => new Emphasis(),
            self::Strong => new Strong(),
            self::Insert => new Insert(),
            self::Highlight => new Highlight(),
            self::Delete => new Delete(),
            self::SingleQuote, self::DoubleQuote => null,
        };
    }
}
