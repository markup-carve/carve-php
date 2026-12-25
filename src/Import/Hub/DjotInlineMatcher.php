<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * The inline matcher of djot.js 0.3.2 with the upstream fixes carve-js carries: one pass over the text finds every
 * event, and a closer turns the event of its opener into the start of a pair. An opener no closer reaches stays text.
 *
 * @internal
 */
final class DjotInlineMatcher
{
    use DjotInlineBrackets;

    /**
     * @var string Where plain text may end.
     */
    private const STOPS = "\n\"'*-<[\\]^_`{~.:+=";

    /**
     * @var string Where djot.js ends a slice it feeds to its attribute parser.
     */
    private const SLICE_ENDS = "\r\n\"'()*+.:<=[\\]^_`\${}~-";

    /**
     * @var array<int, \MarkupCarve\Carve\Import\Hub\DjotInlineMatch>
     */
    private array $matches = [];

    /**
     * The start of the plain text no event has ended yet, -1 for none.
     */
    private int $plain = -1;

    private int $lineEnd = -1;

    /**
     * The backtick count of the open verbatim span, 0 for none.
     */
    private int $fence = 0;

    private DjotInlineEvent $verbatim = DjotInlineEvent::Verbatim;

    private int $verbatimStart = 0;

    private int $contentStart = 0;

    /**
     * @param string $text
     * @param int $attributeFreeEnd Attribute groups before this offset are text.
     */
    public function __construct(private readonly string $text, private readonly int $attributeFreeEnd)
    {
    }

    /**
     * @return array<int, \MarkupCarve\Carve\Import\Hub\DjotInlineMatch>
     */
    public function matches(): array
    {
        $length = strlen($this->text);
        $at = 0;
        while ($at < $this->attributeFreeEnd) {
            $end = min($this->endOfLine($at), $this->attributeFreeEnd - 1);
            $this->readSlice($at, $end);
            $at = $end + 1;
        }
        while ($at < $length) {
            $at = $this->step($at, $this->endOfLine($at), true);
        }
        $this->finish();

        return $this->matches;
    }

    private function endOfLine(int $at): int
    {
        if ($at > $this->lineEnd) {
            $break = strpos($this->text, "\n", $at);
            $this->lineEnd = $break === false ? strlen($this->text) - 1 : $break;
        }

        return $this->lineEnd;
    }

    /**
     * Reads one event. No event looks past `$end`, the last offset of the line or slice.
     *
     * @return int Where the next event starts.
     */
    private function step(int $at, int $end, bool $attributes): int
    {
        if ($this->fence > 0) {
            return $this->closeVerbatim($at, $end);
        }
        $plain = strcspn($this->text, $this->inDestination ? self::STOPS . '()' : self::STOPS, $at, $end - $at + 1);
        if ($plain > 0) {
            $at = $this->plain($at, $plain);
            if ($at > $end) {
                return $at;
            }
        }

        return $this->special($at, $end, $attributes);
    }

    private function special(int $at, int $end, bool $attributes): int
    {
        $char = $this->text[$at];

        return match ($char) {
            "\n" => $this->event(DjotInlineEvent::SoftBreak, $at, $at),
            '.' => $this->ellipsis($at, $end),
            '<' => $this->autolink($at, $end),
            '[' => $this->openBracket($at, $end),
            '\\' => $this->escape($at, $end),
            ']' => $this->closeBracket($at, $end, $attributes),
            '(' => $this->openParenthesis($at),
            ')' => $this->closeParenthesis($at),
            '`' => $this->openVerbatim($at, $end),
            '{' => $this->brace($at, $end, $attributes),
            ':' => $this->pattern('/\G:[\w+-]+:/', DjotInlineEvent::Symbol, $at, $end),
            default => $this->delimiter(DjotDelimiter::from($char), $at, $end),
        };
    }

    private function ellipsis(int $at, int $end): int
    {
        return $end >= $at + 2 && substr($this->text, $at, 3) === '...'
            ? $this->event(DjotInlineEvent::Ellipsis, $at, $at + 2) : $this->plain($at);
    }

    private function plain(int $at, int $width = 1): int
    {
        if ($this->plain < 0) {
            $this->plain = $at;
        }

        return $at + $width;
    }

    private function endPlain(int $at): void
    {
        if ($this->plain >= 0 && $this->plain < $at) {
            $this->matches[] = new DjotInlineMatch(DjotInlineEvent::Text, $this->plain, $at - 1);
        }
        $this->plain = -1;
    }

    private function event(DjotInlineEvent $event, int $start, int $end): int
    {
        $this->add(new DjotInlineMatch($event, $start, $end));

        return $end + 1;
    }

    private function add(DjotInlineMatch $match): void
    {
        $this->endPlain($match->start);
        $this->matches[] = $match;
    }

    private function pattern(string $pattern, DjotInlineEvent $event, int $at, int $end): int
    {
        return preg_match($pattern, $this->text, $match, 0, $at) === 1 && $at + strlen($match[0]) - 1 <= $end
            ? $this->event($event, $at, $at + strlen($match[0]) - 1) : $this->plain($at);
    }

    private function escape(int $at, int $end): int
    {
        $next = $at < $end ? $this->text[$at + 1] : '';
        $break = $at + 1 + strspn($this->text, " \t", $at + 1);
        if ($break <= $end && $this->text[$break] === "\n") {
            if ($this->plain >= 0) {
                $this->endPlain($this->plain + strlen(rtrim(substr($this->text, $this->plain, $at - $this->plain), " \t")));
            }

            return $this->event(DjotInlineEvent::HardBreak, $at, $break);
        }
        if ($next !== '' && ctype_punct($next)) {
            $this->endPlain($at);
            $this->matches[] = new DjotInlineMatch(DjotInlineEvent::Text, $at + 1, $at + 1, escaped: true);

            return $at + 2;
        }

        return $next === ' ' ? $this->event(DjotInlineEvent::NonBreakingSpace, $at, $at + 1) : $this->plain($at);
    }

    /**
     * `<`, content without `<`, `>` or white space, `>`: an email when it matches `[^:]@`, a URL when it matches
     * `[a-zA-Z]:`, otherwise text.
     */
    private function autolink(int $at, int $end): int
    {
        $close = $at + 1 + strcspn($this->text, "<> \t\n\v\f\r", $at + 1);
        if ($close > $end || $this->text[$close] !== '>' || $close === $at + 1) {
            return $this->plain($at);
        }
        $address = substr($this->text, $at + 1, $close - $at - 1);
        if (
            preg_match('/[^:]@|[a-zA-Z]:/', $address) !== 1
            || preg_match('/[' . DjotHtmlRenderer::JS_SPACE . ']/u', $address) === 1
        ) {
            return $this->plain($at);
        }
        $this->add(new DjotInlineMatch(DjotInlineEvent::Autolink, $at, $close, $address));

        return $close + 1;
    }

    private function openVerbatim(int $at, int $end): int
    {
        $this->fence = strspn($this->text, '`', $at, $end - $at + 1);
        $this->contentStart = $at + $this->fence;
        // An escaped `$` is an event of its own, so the plain text holds only those that can open math.
        $before = $this->plain < 0 ? '' : substr($this->text, max($this->plain, $at - 2), min(2, $at - $this->plain));
        $dollars = strspn(strrev($before), '$');
        $this->verbatim = match ($dollars) {
            2 => DjotInlineEvent::DisplayMath,
            1 => DjotInlineEvent::InlineMath,
            default => DjotInlineEvent::Verbatim,
        };
        $this->verbatimStart = $at - $dollars;
        $this->endPlain($this->verbatimStart);

        return $this->contentStart;
    }

    private function closeVerbatim(int $at, int $end): int
    {
        $at += strcspn($this->text, '`', $at, $end - $at + 1);
        if ($at > $end) {
            return $at;
        }
        $width = strspn($this->text, '`', $at, $end - $at + 1);
        $next = $at + $width;
        if ($width !== $this->fence) {
            return $next;
        }
        $content = substr($this->text, $this->contentStart, $at - $this->contentStart);
        $raw = $this->verbatim === DjotInlineEvent::Verbatim && ($this->text[$next] ?? '') === '{'
            && preg_match('/\G\{=([^{}`_' . DjotHtmlRenderer::JS_SPACE . ']+)\}/u', $this->text, $match, 0, $next) === 1
            && $next + strlen($match[0]) - 1 <= $end ? $match[1] : null;
        $this->fence = 0;
        if ($raw !== null) {
            $next += strlen($raw) + 3;
        }
        $this->matches[] = new DjotInlineMatch(
            $raw === null ? $this->verbatim : DjotInlineEvent::RawInline,
            $this->verbatimStart,
            $next - 1,
            self::trimmed($content),
            $raw ?? '',
        );

        return $next;
    }

    /**
     * One space next to a backtick at either end is dropped.
     */
    private static function trimmed(string $content): string
    {
        $content = str_starts_with($content, ' `') ? substr($content, 1) : $content;

        return str_ends_with($content, '` ') ? substr($content, 0, -1) : $content;
    }

    private function brace(int $at, int $end, bool $attributes): int
    {
        if ($at < $end && DjotDelimiter::tryFrom($this->text[$at + 1]) !== null) {
            return $this->event(DjotInlineEvent::OpenMarker, $at, $at);
        }

        return $attributes ? $this->attributes($at) : $this->plain($at);
    }

    /**
     * A refused group is read again as text up to the slice that refused it. djot.js feeds slices that end at a special
     * character, and no event of the second reading looks past its slice.
     */
    private function attributes(int $at): int
    {
        $group = DjotAttributeGroup::read($this->text, $at);
        if ($group->closed) {
            $this->add(new DjotInlineMatch(DjotInlineEvent::Attributes, $at, $group->position, group: $group));

            return $group->position + 1;
        }
        $this->refuseSpan($at);
        $resume = $group->position;
        $length = strlen($this->text);
        while ($resume < $length && !str_contains(self::SLICE_ENDS, $this->text[$resume - 1])) {
            $resume--;
        }
        while ($at < $resume) {
            $end = min($at + strcspn($this->text, self::SLICE_ENDS, $at), $resume - 1);
            $this->readSlice($at, $end);
            $at = $end + 1;
        }

        return $resume;
    }

    private function readSlice(int $at, int $end): void
    {
        while ($at <= $end) {
            $at = $this->step($at, $end, false);
        }
    }

    /**
     * djot.js `betweenMatched`.
     */
    private function delimiter(DjotDelimiter $delimiter, int $at, int $end): int
    {
        $opens = $this->plain < 0 && $this->matches !== []
            && $this->matches[array_key_last($this->matches)]->event === DjotInlineEvent::OpenMarker;
        $next = $this->text[$at + 1] ?? "\n";
        if ($delimiter->needsBrace() && !$opens && $next !== '}') {
            return $delimiter === DjotDelimiter::Delete ? $this->dashes($at, $end) : $this->plain($at);
        }
        $closes = !$opens && $at < $end && $next === '}';
        $before = $at === 0 ? ' ' : $this->text[$at - 1];
        $last = $closes ? $at + 1 : $at;
        $unpaired = $delimiter->unpaired($opens, $closes);
        if ($closes || (!$opens && !str_contains(" \t\r\n", $before))) {
            $opener = $this->lastOpener(($closes ? '{' : '') . $delimiter->value);
            if ($opener !== null && $opener->end !== $at - 1 && !$this->crossesLink($opener)) {
                $this->endPlain($at);
                $this->dropOpeners($opener->start, $at);
                $this->matches[$opener->match]->event = DjotInlineEvent::PairOpen;
                $this->matches[$opener->match]->delimiter = $delimiter;
                $this->matches[] = new DjotInlineMatch(DjotInlineEvent::PairClose, $at, $last, delimiter: $delimiter);

                return $last + 1;
            }
            if ($opener !== null && $opener->end !== $at - 1) {
                return $unpaired === DjotInlineEvent::Text ? $this->plain($at, $last - $at + 1) : $this->event($unpaired, $at, $last);
            }
        }
        $quoteOpens = $delimiter !== DjotDelimiter::SingleQuote || str_contains(" \t\r\n\"'-([", $before);
        if ($opens || (!$closes && $quoteOpens && !str_contains(" \t\r\n", $next))) {
            $this->endPlain($at);
            $this->open(($opens ? '{' : '') . $delimiter->value, $opens ? $at - 1 : $at, $at, $unpaired);

            return $at + 1;
        }

        return $unpaired === DjotInlineEvent::Text ? $this->plain($at, $last - $at + 1) : $this->event($unpaired, $at, $last);
    }

    /**
     * A run of hyphens is all em dashes or all en dashes where its length allows it; the last hyphen before `}` closes
     * a deletion.
     */
    private function dashes(int $at, int $end): int
    {
        $count = strspn($this->text, '-', $at, $end - $at + 1);
        $count -= ($this->text[$at + $count] ?? '') === '}' ? 1 : 0;
        $em = $count % 3 === 0;
        $en = $count % 2 === 0;
        while ($count > 1) {
            $width = $em || (!$en && $count >= 3 && $count !== 4) ? 3 : 2;
            $at = $this->event($width === 3 ? DjotInlineEvent::EmDash : DjotInlineEvent::EnDash, $at, $at + $width - 1);
            $count -= $width;
        }

        return $count === 1 ? $this->plain($at) : $at;
    }

    /**
     * djot.js drops the last line break with the spaces before it, and closes an open verbatim span at the end.
     */
    private function finish(): void
    {
        $length = strlen($this->text);
        $endsLine = str_ends_with($this->text, "\n");
        if ($this->fence > 0) {
            $content = substr($this->text, $this->contentStart);
            $content = $endsLine ? rtrim(substr($content, 0, -1), ' ') : $content;
            $unmatched = $content === '' && $this->fence === 1 && $this->verbatim === DjotInlineEvent::Verbatim;
            // Djot code without content has no Carve spelling, so its lone backtick stays text.
            $this->matches[] = $unmatched
                ? new DjotInlineMatch(DjotInlineEvent::Text, $this->verbatimStart, $this->verbatimStart)
                : new DjotInlineMatch($this->verbatim, $this->verbatimStart, $length - 1, self::trimmed($content));

            return;
        }
        $this->endPlain($length);
        $last = array_key_last($this->matches);
        if ($last === null || !$endsLine || $this->matches[$last]->event !== DjotInlineEvent::SoftBreak) {
            return;
        }
        array_pop($this->matches);
        $text = $this->matches[$last - 1] ?? null;
        if ($text?->event !== DjotInlineEvent::Text) {
            return;
        }
        while ($text->end >= $text->start && $this->text[$text->end] === ' ') {
            $text->end--;
        }
    }
}
