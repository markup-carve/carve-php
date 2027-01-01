<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * The citation groups of a source that stand as the writer copied them. They read back as text and links, so their brackets
 * in the source tell them.
 *
 * @internal
 */
final class CopiedCitations
{
    /**
     * A bracket (a closing one with the attributes behind it), another escape, or a line end with what the lines around it
     * add. An escaped bracket is paired both as a bracket and as text: the writer can escape the first one of a citation,
     * and a citation can hold one, also behind an escaped first one.
     *
     * @var string
     */
    private const TOKENS = '/\\\\[^\r\n[\]]|\\\\?\[|\\\\?\](?:\{[^{}\[\]\r\n]*+\})*+|(?:[ \t]++(*SKIP))?(?:\r\n?|\n)[ \t>]*+/';

    /**
     * @var array<string, int> How often the copied sources hold each citation, by its spelling.
     */
    private array $copies = [];

    /**
     * @var array<int, true> The lengths of the spellings.
     */
    private array $lengths = [];

    /**
     * Whether the brackets of a citation do not pair, so that they cannot tell where it stands.
     */
    public readonly bool $hasUnclosed;

    /**
     * @var array{string, array<string, array<array{int, int}>>} The last source with a range, which is asked several times.
     */
    private array $last = ['', []];

    /**
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs What the tree holds.
     */
    public function __construct(array $constructs)
    {
        $hasUnclosed = false;
        foreach ($constructs as $construct) {
            if ($construct->place->node instanceof CitationGroup) {
                $brackets = count_chars((string)preg_replace('/\\\\./s', '', $construct->place->node->raw));
                $hasUnclosed = $hasUnclosed || $brackets[ord('[')] !== $brackets[ord(']')];
                $spelling = $this->spelling($construct->place->node->raw);
                $this->copies[$spelling] = 0;
                $this->lengths[strlen($spelling)] = true;
            }
        }
        $this->hasUnclosed = $hasUnclosed;
    }

    /**
     * Adds the citations in a copied source. An extension or another citation can hold one too.
     */
    public function addCopied(string $source): void
    {
        foreach ($this->ranges($source) as $spelling => $ranges) {
            $this->copies[$spelling] += count($ranges);
        }
    }

    /**
     * How many citations of the tree stand in `$source` as the tree holds them.
     */
    public function whole(string $source): int
    {
        return array_sum(array_map(count(...), $this->ranges($source)));
    }

    /**
     * The citations that stand in `$source`. Where it holds more of a spelling than the copied sources, a text can have
     * given one, and none of them counts. Nor does one that reads as the label of a link with a target.
     *
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs What `$source` reads as.
     * @param string $source
     *
     * @return array<string, true> By their spelling.
     */
    public function standing(array $constructs, string $source): array
    {
        $starts = $this->copiedStarts($source);
        $standing = array_fill_keys(array_column($starts, 1), true);
        foreach ($starts === [] ? [] : $constructs as $construct) {
            [$end, $spelling] = $starts[$construct->range[0] ?? -1] ?? [null, ''];
            $isLabel = $end !== null && $construct->type === NodeType::Link && ($construct->range[1] ?? 0) > $end;
            if ($isLabel && !$this->isReference($construct)) {
                unset($standing[$spelling]);
            }
        }

        return $standing;
    }

    /**
     * The references without a target of their own that a copied citation and the brackets behind it read as. No node of the
     * tree stands for one. Two citations side by side, and one that holds both brackets, stay as they were copied.
     *
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs What `$source` reads as.
     * @param string $source
     * @param array<int, true> $copied The ids of the constructs that a copied source holds.
     *
     * @return array<int, int> Where the citation of each reference ends, by the id of its construct.
     */
    public function joined(array $constructs, string $source, array $copied): array
    {
        $starts = $this->copiedStarts($source);
        $joined = [];
        foreach ($starts === [] ? [] : $constructs as $construct) {
            $end = $starts[$construct->range[0] ?? -1][0] ?? null;
            if ($end === null || $construct->range === null || !$construct->hasOwnRange || !$this->isReference($construct)) {
                continue;
            }
            $id = spl_object_id($construct);
            [$start, $until] = $construct->range;
            $isBehind = $until > $end && ($source[$end] ?? '') === '[' && !isset($starts[$end]);
            if ($isBehind && !isset($copied[$id]) && !isset($this->copies[substr($source, $start, $until - $start)])) {
                $joined[$id] = $end;
            }
        }

        return $joined;
    }

    /**
     * `$citations` without the spellings of those that end at one of `$ends`.
     *
     * @param array<string, true> $citations
     * @param string $source
     * @param array<int> $ends
     *
     * @return array<string, true>
     */
    public function withoutEnds(array $citations, string $source, array $ends): array
    {
        $isEnd = array_fill_keys($ends, true);
        foreach ($this->copiedStarts($source) as [$end, $spelling]) {
            if (isset($isEnd[$end])) {
                unset($citations[$spelling]);
            }
        }

        return $citations;
    }

    private function isReference(LiveConstruct $construct): bool
    {
        $node = $construct->place->node;

        return $construct->part === LivePart::Node && $node instanceof Link && $node->key !== null;
    }

    /**
     * @return array<int, array{int, string}> The end and the spelling of each citation of `$source` by its start, without
     *     the spellings that a text can have given.
     */
    private function copiedStarts(string $source): array
    {
        $starts = [];
        foreach ($this->ranges($source) as $spelling => $ranges) {
            foreach (count($ranges) <= $this->copies[$spelling] ? $ranges : [] as [$start, $end]) {
                $starts[$start] = [$end, (string)$spelling];
            }
        }

        return $starts;
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs What `$source` reads as.
     * @param string $source
     * @param array<string, true> $citations The spellings of citations.
     *
     * @return array<int, true> The ids of the constructs that stand in one of `$citations`.
     */
    public function in(array $constructs, string $source, array $citations): array
    {
        $ends = [];
        foreach ($citations === [] ? [] : array_intersect_key($this->ranges($source), $citations) as $ranges) {
            foreach ($ranges as [$start, $end]) {
                $ends[$start] = max($end, $ends[$start] ?? 0);
            }
        }
        if ($ends === []) {
            return [];
        }
        ksort($ends);
        $inner = array_filter($constructs, static fn (LiveConstruct $construct): bool => $construct->range !== null);
        usort($inner, static fn (LiveConstruct $a, LiveConstruct $b): int => ($a->range[0] ?? 0) <=> ($b->range[0] ?? 0));
        $ids = [];
        $starts = array_keys($ends);
        $next = 0;
        $until = 0;
        foreach ($inner as $construct) {
            [$from, $to] = $construct->range ?? [0, 0];
            for (; isset($starts[$next]) && $starts[$next] <= $from; $next++) {
                $until = max($until, $ends[$starts[$next]]);
            }
            if ($to <= $until) {
                $ids[spl_object_id($construct)] = true;
            }
        }

        return $ids;
    }

    /**
     * Where the citations stand in `$source`. Only brackets with the length of a citation are compared.
     *
     * @return array<string, array<array{int, int}>> By their spelling.
     */
    private function ranges(string $source): array
    {
        if ($this->copies === [] || !str_contains($source, '[')) {
            return [];
        }
        if ($source !== $this->last[0]) {
            $this->last = [$source, $this->found($source)];
        }

        return $this->last[1];
    }

    /**
     * @return array<string, array<array{int, int}>>
     */
    private function found(string $source): array
    {
        preg_match_all(self::TOKENS, $source, $tokens, PREG_OFFSET_CAPTURE);
        $found = [];
        // The open brackets: all of them, and those without a backslash.
        $open = [[], []];
        // The brackets with a backslash that no bracket without one has closed.
        $escaped = [];
        $added = 0;
        foreach ($tokens[0] as [$token, $at]) {
            $isEscaped = $token[0] === '\\' && ($token[1] === '[' || $token[1] === ']');
            $mark = $isEscaped ? $token[1] : $token[0];
            $at += $isEscaped ? 1 : 0;
            if ($mark === '[') {
                $open[0][] = [$at, $added];
                if ($isEscaped) {
                    $escaped[] = [$at, $added];
                } else {
                    $open[1][] = [$at, $added];
                }
            } elseif ($mark === ']') {
                $end = $at + strlen($token) - ($isEscaped ? 1 : 0);
                $all = array_pop($open[0]);
                $plain = $isEscaped ? null : array_pop($open[1]);
                $starts = array_filter([$all, $plain]);
                if (!$isEscaped) {
                    array_push($starts, ...$this->popBehind($plain[0] ?? -1, $escaped));
                }
                foreach (array_column($starts, 1, 0) as $from => $before) {
                    $this->find($source, [$from, $at + 1], $added - $before, $found);
                    if ($end > $at + 1) {
                        $this->find($source, [$from, $end], $added - $before, $found);
                    }
                }
            } elseif ($mark !== '\\') {
                $added += strlen($token) - 1;
            } elseif ($token === '\\|') {
                $added++;
            }
        }

        return $found;
    }

    /**
     * Takes the brackets behind `$at` from `$open`.
     *
     * @param int $at
     * @param array<array{int, int}> $open
     *
     * @return array<array{int, int}>
     */
    private function popBehind(int $at, array &$open): array
    {
        $behind = [];
        while ($open !== [] && end($open)[0] > $at) {
            $behind[] = array_pop($open);
        }

        return $behind;
    }

    /**
     * Adds `$range` to `$found` where a citation stands there.
     *
     * @param string $source
     * @param array{int, int} $range
     * @param int $added How many bytes the lines and cells around it add in `$range`.
     * @param array<string, array<array{int, int}>> $found
     */
    private function find(string $source, array $range, int $added, array &$found): void
    {
        $length = $range[1] - $range[0];
        if (!isset($this->lengths[$length - $added])) {
            return;
        }
        $spelling = substr($source, $range[0], $length);
        $spelling = $added === 0 && !str_contains($spelling, "\r") ? $spelling : $this->spelling($spelling);
        if (isset($this->copies[$spelling])) {
            $found[$spelling][] = $range;
        }
    }

    /**
     * `$raw` without what the lines and cells around it add.
     */
    private function spelling(string $raw): string
    {
        return (string)preg_replace(
            ['/\\\\[^|\r\n](*SKIP)(*FAIL)|\\\\\|/', '/(?:[ \t]++(*SKIP))?(?:\r\n?|\n)[ \t>]*+/'],
            ['|', "\n"],
            $raw,
        );
    }
}
