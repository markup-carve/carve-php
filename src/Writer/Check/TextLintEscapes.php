<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Lint\Linter;

/**
 * C2-W-146. The lint ranges refer to the current spelling, including the blank line before a later group.
 *
 * @internal
 */
final readonly class TextLintEscapes
{
    /**
     * Necessary source marks only. The lint model decides the owner, masking and actual finding.
     */
    public function possible(string $source): bool
    {
        return $this->titlePairs($source) || preg_match(
            '%</?[a-zA-Z][a-zA-Z0-9_:-]*+(?:/?>|\s)|[*/_~=]\{|~~~|:::\S'
            . '|(?<!\])\{(?!(?:(?<=\A\{)|(?<=\n\n\{))#[a-zA-Z0-9._:-]++\}\n=++ )[.#_a-zA-Z]'
            . '|\*[a-zA-Z0-9_][^*\n\x60{<!\\\\\x25]*+(?:$|[^*])'
            . '|(?:^|[\s(\[{])(?<!\]\()/[a-zA-Z0-9_][^/\n\x60{<!\\\\\x25]*+(?:$|[^/])'
            . '|\|[^|\n]++$|\\\\\|$%m',
            $source,
        ) !== 0;
    }

    /**
     * A shortcut may already have settled a different structural repair. Only accept changes to lint escapes.
     */
    public function sameSpelling(string $before, string $after): bool
    {
        $marks = '%\\\\(?=[*/_~={|<:^])%';

        return preg_replace($marks, '', rtrim($before, "\n")) === preg_replace($marks, '', rtrim($after, "\n"));
    }

    /**
     * A code title participates in the pair round when its text has an unambiguous quoted spelling.
     */
    public function titlePairs(string $source): bool
    {
        return str_contains($source, '```') && preg_match('%```[^"\n]*+"[^"\n\\\\]*[_~=*][^"\n\\\\]*+"%', $source) === 1;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param bool $first
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $asked
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function together(WriterState $w, bool $first, array $group, array $asked): array
    {
        $tree = $w->parsed?->readonly();
        $writer = $w->groupWriter;
        if (!$tree instanceof Document || !$writer instanceof TreeGroupWriter) {
            return $asked;
        }
        $source = implode("\n", $w->lines) . "\n";
        $prefix = $first ? '' : "\n";
        $places = [];
        foreach ((new Linter())->writerFindings($prefix . $source, $tree) as $entry) {
            if ($entry->range !== null) {
                $places[$entry->range->startOffset - strlen($prefix)] = true;
            }
        }
        if ($places === []) {
            return $asked;
        }
        $seen = [];
        foreach ($asked as $escape) {
            $seen[spl_object_id($escape->node)][$escape->at] = true;
        }
        foreach ($writer->textEscapes($w, $group, $source, $places, $asked === []) as $escape) {
            if (!isset($seen[spl_object_id($escape->node)][$escape->at])) {
                $asked[] = $escape;
            }
        }

        return $asked;
    }

    /**
     * A line reports its first tag. In a continuous run of plain text each simple tag exposes the next one.
     * Stop at a change of syntax or owner. Other simultaneous findings still need their own readback round.
     *
     * @param string $source
     * @param array<int, int> $text Packed text offsets from the marked write.
     * @param array<int, true> $places
     *
     * @return array<int, true>
     */
    public function consecutive(string $source, array $text, array $places): array
    {
        $at = array_key_first($places);
        if (count($places) !== 1 || $at === null || !isset($text[$at])) {
            return $places;
        }
        if ($source[$at] === '*' || $source[$at] === '/') {
            return $places + $this->precedingOpeners($source, $text, $at);
        }
        if ($source[$at] !== '<' || !$this->independentTags($source, $at)) {
            return $places;
        }
        $owner = $text[$at] >> 32;
        $tag = '%\G</?[a-zA-Z][a-zA-Z0-9_:-]*+/?>[a-zA-Z0-9 \t.,:;=!?-]*+%';
        for ($next = $at; preg_match($tag, $source, $match, 0, $next) === 1; $next += strlen($match[0])) {
            if (!isset($text[$next]) || ($text[$next] >> 32) !== $owner) {
                break;
            }
            $places[$next] = true;
        }

        // Masking a tag can also complete an earlier tag whose attribute list it interrupted.
        $before = substr($source, 0, $at);
        if (preg_match('%(?:</?[a-zA-Z][a-zA-Z0-9_:-]*+[ \t]++)++$%D', $before, $prefix, PREG_OFFSET_CAPTURE)) {
            for ($i = $prefix[0][1]; $i < $at; $i++) {
                if ($source[$i] === '<' && isset($text[$i]) && ($text[$i] >> 32) === $owner) {
                    $places[$i] = true;
                }
            }
        }

        return $places;
    }

    /**
     * An earlier incomplete tag, a pending attribute or competing highlight partners can change the next round.
     */
    private function independentTags(string $source, int $at): bool
    {
        $prefix = substr($source, 0, $at);
        if (strpbrk($prefix, '{"') !== false || preg_match('%\n[^\n]*\{%D', $source)) {
            return false;
        }
        if (str_contains($source, '=') && preg_match('%[^\s=]=</?[a-zA-Z][^>]*>[^\s]*=%', $source)) {
            return false;
        }

        return true;
    }

    /**
     * Only the last delimiter of a run can be unclosed. A backslash masks it for an earlier run on the line,
     * but it still counts as a later delimiter for its own run. Stop at an intervening non-opener.
     *
     * @param string $source
     * @param array<int, int> $text
     * @param int $at
     *
     * @return array<int, true>
     */
    private function precedingOpeners(string $source, array $text, int $at): array
    {
        $places = [];
        $owner = $text[$at] >> 32;
        if (strpos($source, $source[$at], $at + 1) !== false) {
            return [];
        }
        $crossed = false;
        $boundary = false;
        for ($i = $at - 1; $i > 0; $i--) {
            if ($source[$i] === "\n") {
                $crossed = true;
            } elseif (!isset($text[$i]) && str_contains('[]`*', $source[$i])) {
                $boundary = true;
            }
            if ($source[$i] !== $source[$at]) {
                continue;
            }
            if (!$boundary || !isset($text[$i]) || ($text[$i] >> 32) === $owner || ($text[$i] & 0xFFFFFFFF) === 0) {
                break;
            }
            $pattern = $crossed ? '%\G[ \t][*/][a-zA-Z0-9_]++(?=\n)%' : '%\G[ \t][*/][a-zA-Z0-9_]++(?=[ \t])%';
            if (preg_match($pattern, $source, $match, 0, $i - 1) !== 1) {
                break;
            }
            $places[$i] = true;
            $owner = $text[$i] >> 32;
            $crossed = $boundary = false;
        }

        return $places;
    }
}
