<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Node as EngineNode;

/**
 * C2-W-090, C2-W-125 case six: the characters of a text that join the sign of smart punctuation beside them to another
 * run (C2-I-115). Such a run is no construct, so no parse of it reports an opener.
 *
 * @internal
 */
final readonly class SignRuns
{
    /**
     * The characters behind a sign that can change how it reads.
     *
     * @var string
     */
    private const TAIL = '/\A[<>=!+-]{1,5}/';

    /**
     * The end of a text that the run of the sign behind it takes in.
     *
     * @var string
     */
    private const HEAD = '/(<?)(-*+|=*+)\z/';

    /**
     * The bars of a text that decide how the run of the sign behind it reads: one more than an arrow has.
     *
     * @var int
     */
    private const DECIDING_BARS = Atom::ARROW_MAX + 1;

    /**
     * The offsets to escape in each text of one list of inline nodes.
     *
     * @param array<int, string> $texts The values of its texts by position.
     * @param array<int, string> $signs The sources of its signs by position.
     *
     * @return array<int, array<int>> By the position of the text.
     */
    public function offsets(array $texts, array $signs): array
    {
        $offsets = [];
        foreach ($signs === [] ? [] : $texts as $at => $value) {
            $found = $value === '' ? [] : $this->ofText($value, $texts, $signs, $at);
            if ($found !== []) {
                $offsets[$at] = $found;
            }
        }

        return $offsets;
    }

    /**
     * Whether the reader takes the end of `$text` and `$signs` behind it as one run, of text or of a sign.
     */
    private function joinsHead(string $text, string $signs): bool
    {
        $head = $this->head($text);

        return $head !== '' && $this->text($this->parsed($head . $signs)[0] ?? null) !== $head;
    }

    private function isDash(string $source): bool
    {
        return $source === Tables::SMART_SOURCES['en_dash'] || $source === Tables::SMART_SOURCES['em_dash'];
    }

    /**
     * @param string $value
     * @param array<int, string> $texts
     * @param array<int, string> $signs
     * @param int $at
     *
     * @return array<int>
     */
    private function ofText(string $value, array $texts, array $signs, int $at): array
    {
        $offsets = [];
        $before = $signs[$at - 1] ?? '';
        for ($first = $at - 2; $this->isDash($before) && $this->isDash($signs[$first] ?? ''); $first--) {
            $before = $signs[$first] . $before;
        }
        if ($before !== '' && $this->takesTail($before, $this->tail($texts, $signs, $at))) {
            $offsets[] = 0;
        }
        $behind = $signs[$at + 1] ?? '';
        if ($behind === '') {
            return $offsets;
        }
        for ($end = $at + 2; $this->isDash($signs[$end - 1] ?? '') && $this->isDash($signs[$end] ?? ''); $end++) {
            $behind .= $signs[$end];
        }
        $tail = $this->tail($texts, $signs, $end);
        if ($this->joinsHead($value, $behind) || ($tail !== '' && $this->joinsHead($value, $behind . $tail))) {
            $offsets[] = strlen($value) - 1;
        }

        return $offsets;
    }

    /**
     * The characters from the text at `$at` on that can change how the sign before it reads.
     *
     * @param array<int, string> $texts
     * @param array<int, string> $signs
     * @param int $at
     */
    private function tail(array $texts, array $signs, int $at): string
    {
        $text = $texts[$at] ?? '';
        $tail = $this->tailOf($text);
        if ($tail === '' || $tail !== $text) {
            return $tail;
        }
        for ($at++; $this->isDash($signs[$at] ?? ''); $at++) {
            $tail .= $signs[$at];
        }

        return $tail . $this->tailOf($texts[$at] ?? $signs[$at] ?? '');
    }

    private function takesTail(string $signs, string $tail): bool
    {
        if ($tail === '') {
            return false;
        }
        $nodes = $this->parsed($signs . $tail);
        $start = $this->text($nodes[0] ?? null);

        // C2-W-088: a sign behind the plus or behind the whole source is reported and escaped as such.
        return $start !== null && (count($nodes) === 1 || ($start !== '+' && $start !== $signs));
    }

    private function tailOf(string $text): string
    {
        return preg_match(self::TAIL, $text, $match) === 1 ? $match[0] : '';
    }

    private function head(string $text): string
    {
        preg_match(self::HEAD, $text, $match);

        return ($match[1] ?? '') . substr($match[2] ?? '', -self::DECIDING_BARS);
    }

    private function text(?EngineNode $node): ?string
    {
        $value = $node?->type === 'text' ? $node->f['value'] ?? '' : null;

        return is_string($value) ? $value : null;
    }

    /**
     * The probe is read without the abbreviations of the document, whose keys could hold its characters.
     *
     * @return list<\MarkupCarve\Carve\Node>
     */
    private function parsed(string $source): array
    {
        return InlineRunner::parse($source, [0, strlen($source)], new InlineContext());
    }
}
