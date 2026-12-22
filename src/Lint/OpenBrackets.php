<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\AttributeMemo;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Inline\Chars;

/**
 * The bracket stack of the part of a line before a comment.
 *
 * @internal
 */
final class OpenBrackets
{
    /**
     * C2-I-094: the name of an inline extension, whose bracket holds content and no label.
     *
     * @var string
     */
    private const EXTENSION_NAME = '/^(?:[A-Za-z]|[A-Za-z_][\w-]*[A-Za-z0-9])\z/';

    /**
     * @var string
     */
    private const NAME_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-';

    /**
     * @var string
     */
    private const MARKS = '[]{\\';

    /**
     * What stands before a `[` that is no ordinary pair, unless a caret follows it.
     */
    private const OPENS_OTHER = self::NAME_CHARS . '^]';

    /**
     * @var list<\MarkupCarve\Carve\Lint\BracketKind>
     */
    private array $open = [];

    private int $notes = 0;

    /**
     * The last `]` that closed an ordinary pair.
     */
    private int $pairEnd = -1;

    private readonly LabelEnds $ends;

    /**
     * @param string $source
     * @param string $text The source with its closed nodes masked, byte for byte.
     */
    public function __construct(private readonly string $source, private readonly string $text)
    {
        $this->ends = new LabelEnds($source);
    }

    /**
     * Whether the source ends inside the label of a full reference or of a footnote reference.
     */
    public function leavesLabelOpen(): bool
    {
        $length = strlen($this->text);
        $last = $this->ends->last();
        // No `]` stands behind the last end, so a label there follows it directly or is a footnote label.
        $candidate = ($this->text[$last + 1] ?? '') === '[' || ($last + 1 < $length && strpos($this->text, '[^', $last + 1) !== false);
        if (!$candidate) {
            return false;
        }
        $memo = null;
        $at = strcspn($this->text, self::MARKS);
        while ($at < $length) {
            $mark = $this->text[$at];
            if ($mark === '[') {
                $kind = $this->kind($at);
                if ($kind === BracketKind::Pair) {
                    $this->open[] = $kind;
                    $at++;
                } elseif ($kind === BracketKind::Label && $at > $last) {
                    // C2-I-076: a label is taken whole up to the next `]` of the source, before any atom in it is read.
                    return true;
                } else {
                    $at = $this->take($kind, $at) + 1;
                }
            } elseif ($mark === ']') {
                $this->close($at++);
            } elseif ($mark === '{') {
                $memo ??= new AttributeMemo();
                $at = max($at + 1, AttributeParser::read($this->source, $at, $length, new Attrs(), false, $memo));
            } else {
                $at += 2;
            }
            if ($at < $length) {
                $at += strcspn($this->text, self::MARKS, $at);
            }
        }

        return false;
    }

    /**
     * C2-I-090, C2-I-129: whether the text before a byte ends in a character that no extension starts behind.
     */
    public static function barsExtension(string $text, int $at): bool
    {
        if ($at > 0 && $text[$at - 1] === ':') {
            return !Support::escaped($text, $at - 1);
        }

        return Chars::isWord(Chars::before($text, $at));
    }

    private function close(int $at): void
    {
        $kind = array_pop($this->open);
        if ($kind === BracketKind::Note) {
            $this->notes--;
        } elseif ($kind === BracketKind::Pair) {
            $this->pairEnd = $at;
        }
    }

    /**
     * Opens the `[` at a byte and returns the last byte read: a complete footnote label is passed whole (C2-I-076).
     */
    private function take(BracketKind $kind, int $at): int
    {
        if ($kind === BracketKind::Text) {
            return $at;
        }
        if ($kind === BracketKind::Label && ($this->source[$at + 1] ?? '') === '^') {
            return $this->ends->close($at) ?? $at;
        }
        $this->open[] = $kind === BracketKind::Label ? BracketKind::Pair : $kind;
        if ($kind === BracketKind::Note) {
            $this->notes++;
        }

        return $at;
    }

    /**
     * What the `[` at a byte opens where no `]` cuts a label short.
     */
    private function kind(int $at): BracketKind
    {
        $next = $this->text[$at + 1] ?? '';
        if ($next !== '^' && ($at === 0 || !str_contains(self::OPENS_OTHER, $this->text[$at - 1]))) {
            return BracketKind::Pair;
        }
        if ($this->followsExtensionName($at)) {
            return BracketKind::Extension;
        }
        $before = $this->markBefore($at);
        // C2-I-089: an inline footnote holds no footnote reference and no inline footnote.
        if ($this->notes === 0) {
            // `{^` opens a superscript.
            if ($before === '^' && $this->markBefore($at - 1) !== '{') {
                return BracketKind::Note;
            }
            if ($next === '^' && $before !== '!') {
                return $this->ends->isEmptyFootnote($at) ? BracketKind::Text : BracketKind::Label;
            }
        }

        // C2-I-078: a label that starts with an at-sign or a caret is no reference label.
        return $at > 0 && $this->pairEnd === $at - 1 && $next !== '@' && $next !== '^' ? BracketKind::Label : BracketKind::Pair;
    }

    /**
     * The character before a byte when no backslash escapes it.
     */
    private function markBefore(int $at): string
    {
        return $at > 0 && !Support::escaped($this->text, $at - 1) ? $this->text[$at - 1] : '';
    }

    private function followsExtensionName(int $at): bool
    {
        $start = $at;
        while ($start > 0 && str_contains(self::NAME_CHARS, $this->text[$start - 1])) {
            $start--;
        }
        $colon = $start - 1;

        return $colon >= 0 && $this->text[$colon] === ':'
            && preg_match(self::EXTENSION_NAME, substr($this->text, $start, $at - $start)) === 1
            && !Support::escaped($this->text, $colon) && !self::barsExtension($this->text, $colon);
    }
}
