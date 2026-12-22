<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\AttributeMemo;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Inline\Chars;

/**
 * The bracket stack of a content, read from comment to comment.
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
     * What opens each kind on the stack; a held caret is text. A note that may be text is no note for the brackets in it,
     * and an extension bracket takes no label either.
     *
     * @var array<string, string>
     */
    private const SPELLINGS = ['N' => ' :s[', 'X' => ' :s[', 'P' => '[', 'H' => '['];

    /**
     * The last `]` that closed an ordinary pair.
     */
    private int $pairEnd = -2;

    /**
     * The last `]` that closed a note.
     */
    private int $lastNoteEnd = -2;

    /**
     * @var list<int> The `[^` that open a footnote label outside a note, since the last `takeCarets()`.
     */
    private array $carets = [];

    /**
     * The values of the open kinds, one byte each: a line can hold hundreds of thousands of openers. Only the first
     * `$depth` bytes count.
     */
    private string $open = '';

    private int $depth = 0;

    /**
     * @var list<int> The places of the open notes in the stack; the parsed reading keeps none.
     */
    private array $openNotes = [];

    private ?int $cutLabel = null;

    private int $at = 0;

    private int $lineEnd = 0;

    /**
     * The end of the outermost note of the parse that was read last.
     */
    private int $noteEnd = 0;

    /**
     * The end of the footnote reference that was read last; a `^[` in its label opens no note (C2-I-076).
     */
    private int $labelEnd = 0;

    private readonly string $text;

    private readonly LabelEnds $ends;

    private ?AttributeMemo $memo = null;

    /**
     * @param \MarkupCarve\Carve\Lint\BracketText $part
     * @param \MarkupCarve\Carve\Lint\CaretReading $reading
     */
    public function __construct(private readonly BracketText $part, private readonly CaretReading $reading)
    {
        $this->text = $part->text;
        $this->ends = new LabelEnds($part->source);
    }

    /**
     * Reads on to a byte and returns the unmatched `]` and `[` on the way.
     *
     * @return array{int, int}
     */
    public function advance(int $to): array
    {
        $closed = $opened = 0;
        while (true) {
            if ($this->at < $to) {
                $this->at += strcspn($this->text, self::MARKS, $this->at, $to - $this->at);
            }
            if ($this->at >= $to) {
                return [$closed, $opened];
            }
            $at = $this->at;
            switch ($this->text[$at]) {
                case '[':
                    $depth = $this->depth;
                    $this->at = $this->open($at);
                    $opened += $this->depth - $depth;

                    break;
                case ']':
                    $this->close($at);
                    if ($opened > 0) {
                        $opened--;
                    } else {
                        $closed++;
                    }
                    $this->at++;

                    break;
                case '{':
                    $this->memo ??= new AttributeMemo();
                    $end = AttributeParser::read($this->part->source, $at, $this->lineEnd($at), new Attrs(), false, $this->memo);
                    $this->at = max($at + 1, $end);

                    break;
                default:
                    $this->at += 2;
            }
        }
    }

    public function pairEnd(): int
    {
        return $this->pairEnd;
    }

    public function lastNoteEnd(): int
    {
        return $this->lastNoteEnd;
    }

    /**
     * The `[^` read since the last call that open a footnote label where no note holds them.
     *
     * @return list<int>
     */
    public function takeCarets(): array
    {
        $carets = $this->carets;
        $this->carets = [];

        return $carets;
    }

    /**
     * Reads on to a byte and marks the stack there.
     */
    public function mark(int $at): BracketMark
    {
        $this->advance($at);
        $notes = count($this->openNotes);

        return new BracketMark($this->depth, $notes === 0 ? null : $this->openNotes[$notes - 1]);
    }

    public function depth(): int
    {
        return $this->depth;
    }

    /**
     * The first `[` of a label that the content does not close.
     */
    public function cutLabel(): ?int
    {
        return $this->cutLabel;
    }

    /**
     * Source that opens the same brackets as those from one place of the stack to another.
     */
    public function spelling(int $from, int $to): string
    {
        $spellings = self::SPELLINGS;
        if ($this->reading === CaretReading::InNote) {
            $spellings[BracketKind::Note->value] = '^[';
        }

        return strtr(substr($this->open, $from, $to - $from), $spellings);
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

    private function lineEnd(int $at): int
    {
        if ($this->lineEnd <= $at) {
            $feed = strpos($this->part->source, "\n", $at);
            $this->lineEnd = $feed === false ? strlen($this->text) : $feed;
        }

        return $this->lineEnd;
    }

    private function close(int $at): void
    {
        if ($this->depth === 0) {
            return;
        }
        $kind = BracketKind::from($this->open[--$this->depth]);
        if ($kind === BracketKind::Note) {
            array_pop($this->openNotes);
            $this->lastNoteEnd = $at;
        }
        $caret = $kind === BracketKind::Note || $kind === BracketKind::Held;
        if ($kind === BracketKind::Pair || ($caret && $this->reading === CaretReading::InNote)) {
            $this->pairEnd = $at;
        }
    }

    /**
     * Opens the `[` at a byte and returns where to read on: a complete label is passed whole (C2-I-076).
     */
    private function open(int $at): int
    {
        $held = $this->reading === CaretReading::InNote || ($this->reading === CaretReading::Parsed && $at < $this->noteEnd);
        $kind = $this->kind($at, $held);
        if ($kind === BracketKind::Text) {
            return $at + 1;
        }
        if ($kind === BracketKind::Label) {
            return ($this->ends->close($at) ?? $at) + 1;
        }
        if ($kind === BracketKind::Note) {
            $this->noteEnd = max($this->noteEnd, $this->part->notes[$at - 1] ?? 0);
            if ($at < $this->labelEnd || ($held && $this->reading === CaretReading::Parsed)) {
                $kind = BracketKind::Held;
            } elseif ($this->reading !== CaretReading::Parsed) {
                $this->openNotes[] = $this->depth;
            }
        }
        $this->open[$this->depth++] = $kind->value;

        return $at + 1;
    }

    /**
     * @param int $at
     * @param bool $held Whether a note holds the bracket.
     */
    private function kind(int $at, bool $held): BracketKind
    {
        $next = $this->text[$at + 1] ?? '';
        if ($next !== '^' && ($at === 0 || !str_contains(self::OPENS_OTHER, $this->text[$at - 1]))) {
            return BracketKind::Pair;
        }
        if ($this->followsExtensionName($at)) {
            return BracketKind::Extension;
        }
        $before = $this->markBefore($at);
        // `{^` opens a superscript.
        if ($before === '^' && $this->markBefore($at - 1) !== '{') {
            return BracketKind::Note;
        }
        if ($next === '^' && $before !== '!') {
            $this->labelEnd = max($this->labelEnd, $this->part->footnotes[$at] ?? 0);
            $this->carets[] = $at;

            return $held ? BracketKind::Held : $this->footnoteKind($at);
        }

        // A caret pair read as an ordinary one may carry a label that is no node of the parse; it is passed whole (C2-I-076).
        $label = $this->reading !== CaretReading::Parsed && $this->pairEnd === $at - 1 && $next !== '@' && $next !== '^';

        // `[]` makes a pair with a key a collapsed reference.
        $label = $label && $this->closesLabel($at)
            && ($next === ']' ? !$this->endsBlankPair($at) : !$this->ends->isBlank($at + 1));

        return $label ? BracketKind::Label : BracketKind::Pair;
    }

    /**
     * What a `[^` outside a note is: C2-I-087 and C2-I-077 make it text where its label is empty or cut.
     */
    private function footnoteKind(int $at): BracketKind
    {
        if (isset($this->part->footnotes[$at])) {
            return BracketKind::Label;
        }

        if (!$this->closesLabel($at) || $this->ends->isBlank($at + 2)) {
            return BracketKind::Text;
        }

        return $this->reading === CaretReading::Labels ? BracketKind::Label : BracketKind::Pair;
    }

    /**
     * Whether the pair that ends before a byte holds only space.
     */
    private function endsBlankPair(int $at): bool
    {
        $before = $at - 2;
        while ($before > 0 && str_contains(" \t\n", $this->text[$before])) {
            $before--;
        }

        return $before >= 0 && $this->text[$before] === '[' && !Support::escaped($this->text, $before);
    }

    private function closesLabel(int $at): bool
    {
        if ($this->ends->close($at) !== null) {
            return true;
        }
        if ($this->ends->reachEnd()) {
            $this->cutLabel ??= $at;
        }

        return false;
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
