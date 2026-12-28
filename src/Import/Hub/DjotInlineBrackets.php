<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * The brackets of the djot.js inline matcher: links, images, reference labels, spans and footnote references.
 *
 * @internal
 */
trait DjotInlineBrackets
{
    /**
     * @var array<string, array<int, \MarkupCarve\Carve\Import\Hub\DjotInlineOpener>> The openers no closer has reached, by kind.
     */
    private array $openers = [];

    private bool $inDestination = false;

    /**
     * @var array{int, int, int}|null The matches of the last span's brackets and the offset where its attributes start.
     */
    private ?array $pendingSpan = null;

    private function open(string $kind, int $start, int $end, DjotInlineEvent $unpaired): void
    {
        $this->openers[$kind][] = new DjotInlineOpener(count($this->matches), $start, $end);
        $this->matches[] = new DjotInlineMatch($unpaired, $start, $end);
    }

    private function lastOpener(string $kind): ?DjotInlineOpener
    {
        $openers = $this->openers[$kind] ?? [];

        return $openers === [] ? null : $openers[array_key_last($openers)];
    }

    /**
     * Inside a link destination a delimiter does not close an opener from before the link.
     */
    private function crossesLink(DjotInlineOpener $opener): bool
    {
        $link = $this->inDestination ? $this->lastOpener('[') : null;

        return $link?->target === DjotInlineEvent::DestinationOpen && $opener->start < $link->start;
    }

    /**
     * djot.js `clearOpeners`: a pair drops the openers inside it, and a bracket whose label ended inside it is open again.
     */
    private function dropOpeners(int $start, int $end): void
    {
        foreach (array_keys($this->openers) as $kind) {
            $last = count($this->openers[$kind]) - 1;
            for ($at = $last; $at >= 0; $at--) {
                $opener = $this->openers[$kind][$at];
                if ($opener->start >= $start && $opener->end <= $end) {
                    // A splice copies the whole stack.
                    $at === $last-- ? array_pop($this->openers[$kind]) : array_splice($this->openers[$kind], $at, 1);
                } elseif ($opener->labelEnd > $start && $opener->labelEnd <= $end) {
                    $opener->forget();
                } else {
                    break;
                }
            }
            if ($last < 0) {
                unset($this->openers[$kind]);
            }
        }
    }

    private function openBracket(int $at, int $end): int
    {
        $close = ($this->text[$at + 1] ?? '') === '^' ? strpos($this->text, ']', $at + 2) : false;
        if ($close !== false && $close > $at + 2 && $close <= $end && !$this->holdsBracket($at + 2, $close)) {
            return $this->event(DjotInlineEvent::NoteReference, $at, $close);
        }
        $this->endPlain($at);
        $this->open('[', $at, $at, DjotInlineEvent::Text);

        return $at + 1;
    }

    /**
     * An unescaped `[` in a footnote label leaves its opener to the links (carve#7256).
     */
    private function holdsBracket(int $from, int $close): bool
    {
        $label = substr($this->text, $from, $close - $from);

        return str_contains($label, '[') && preg_match('/(?<!\\\\)(?:\\\\\\\\)*\[/', $label) === 1;
    }

    private function closeBracket(int $at, int $end, bool $attributes): int
    {
        $opener = $this->lastOpener('[');
        if ($opener === null) {
            return $this->plain($at);
        }
        if ($opener->target === DjotInlineEvent::ReferenceOpen) {
            return $this->closeLink($opener, $at, DjotInlineEvent::ReferenceClose);
        }
        $next = $at < $end ? $this->text[$at + 1] : '';
        if ($next === '{') {
            $this->matches[$opener->match]->event = DjotInlineEvent::SpanOpen;
            $this->event(DjotInlineEvent::SpanClose, $at, $at);
            $this->dropOpeners($opener->start, $at);
            $this->pendingSpan = $attributes ? [$opener->match, count($this->matches) - 1, $at + 1] : null;

            return $at + 1;
        }
        if ($next !== '[' && $next !== '(') {
            return $this->plain($at);
        }
        if ($next === '(') {
            unset($this->openers['(']);
            $this->inDestination = true;
        }
        $this->event(DjotInlineEvent::Text, $at, $at);
        $opener->expect(
            $next === '(' ? DjotInlineEvent::DestinationOpen : DjotInlineEvent::ReferenceOpen,
            count($this->matches) - 1,
            $at + 1,
        );
        $this->matches[] = new DjotInlineMatch(DjotInlineEvent::Text, $at + 1, $at + 1);
        $this->dropOpeners($opener->start + 1, $at - 1);

        return $at + 2;
    }

    private function openParenthesis(int $at): int
    {
        $this->openers['('][] = new DjotInlineOpener(-1, $at, $at);

        return $this->plain($at);
    }

    private function closeParenthesis(int $at): int
    {
        if ($this->lastOpener('(') !== null) {
            array_pop($this->openers['(']);

            return $this->plain($at);
        }
        $opener = $this->lastOpener('[');
        if ($opener?->target !== DjotInlineEvent::DestinationOpen) {
            return $this->plain($at);
        }
        $this->inDestination = false;

        return $this->closeLink($opener, $at, DjotInlineEvent::DestinationClose);
    }

    private function closeLink(DjotInlineOpener $opener, int $at, DjotInlineEvent $close): int
    {
        $image = $opener->start > 0 && $this->text[$opener->start - 1] === '!' && ($this->text[$opener->start - 2] ?? '') !== '\\'
            && $this->endsImageMarker($opener);
        $this->matches[$opener->match]->event = $image ? DjotInlineEvent::ImageOpen : DjotInlineEvent::LinkOpen;
        $this->matches[$opener->labelMatch]->event = DjotInlineEvent::LabelClose;
        $this->event($close, $at, $at);
        $target = $this->matches[$opener->labelMatch + 1];
        $target->event = $opener->target ?? DjotInlineEvent::Text;
        $target->close = count($this->matches) - 1;
        $this->dropOpeners($opener->start, $at);

        return $at + 1;
    }

    /**
     * Takes the `!` before an image off the text that holds it.
     */
    private function endsImageMarker(DjotInlineOpener $opener): bool
    {
        $before = $this->matches[$opener->match - 1] ?? null;
        if ($before === null || $before->event !== DjotInlineEvent::Text || $before->end !== $opener->start - 1) {
            return false;
        }
        if ($before->start === $before->end) {
            $before->event = DjotInlineEvent::ImageMarker;
        } else {
            $before->end--;
        }

        return true;
    }

    /**
     * `[text]{` is a span only before a valid attribute group; otherwise both brackets are text.
     */
    private function refuseSpan(int $brace): void
    {
        if ($this->pendingSpan === null || $this->pendingSpan[2] !== $brace) {
            return;
        }
        $this->matches[$this->pendingSpan[0]]->event = DjotInlineEvent::Text;
        $this->matches[$this->pendingSpan[1]]->event = DjotInlineEvent::Text;
        $this->pendingSpan = null;
    }
}
