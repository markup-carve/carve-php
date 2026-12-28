<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\CitationGroup;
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
     * and a citation can hold one.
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
     * @var array{string, array<string, array<array{int, int}>>} The last source with a range, which is asked several times.
     */
    private array $last = ['', []];

    /**
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs What the tree holds.
     */
    public function __construct(array $constructs)
    {
        foreach ($constructs as $construct) {
            if ($construct->place->node instanceof CitationGroup) {
                $spelling = $this->spelling($construct->place->node->raw);
                $this->copies[$spelling] = 0;
                $this->lengths[strlen($spelling)] = true;
            }
        }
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
     * The citations that stand in `$source`. Where it holds more of a spelling than the copied sources, a text can have
     * given one, and none of them counts. Nor does one that reads as a reference with the brackets behind it: only a
     * backslash in it keeps a link that stands there.
     *
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs What `$source` reads as.
     * @param string $source
     *
     * @return array<string, true> By their spelling.
     */
    public function standing(array $constructs, string $source): array
    {
        $standing = [];
        $starts = [];
        foreach ($this->ranges($source) as $spelling => $ranges) {
            if (count($ranges) <= $this->copies[$spelling]) {
                $standing[$spelling] = true;
                foreach ($ranges as [$start, $end]) {
                    $starts[$start] = [$end, $spelling];
                }
            }
        }
        foreach ($starts === [] ? [] : $constructs as $construct) {
            [$end, $spelling] = $starts[$construct->range[0] ?? -1] ?? [null, ''];
            if ($end !== null && $construct->type === NodeType::Link && ($construct->range[1] ?? 0) > $end) {
                unset($standing[$spelling]);
            }
        }

        return $standing;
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
     * @return array<int, true> Where a citation starts in `$source`.
     */
    public function starts(string $source): array
    {
        $starts = [];
        foreach ($this->ranges($source) as $ranges) {
            foreach ($ranges as [$start]) {
                $starts[$start] = true;
            }
        }

        return $starts;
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
        $added = 0;
        foreach ($tokens[0] as [$token, $at]) {
            $isEscaped = $token[0] === '\\' && ($token[1] === '[' || $token[1] === ']');
            $mark = $isEscaped ? $token[1] : $token[0];
            $at += $isEscaped ? 1 : 0;
            if ($mark === '[') {
                $open[0][] = [$at, $added];
                if (!$isEscaped) {
                    $open[1][] = [$at, $added];
                }
            } elseif ($mark === ']') {
                $end = $at + strlen($token) - ($isEscaped ? 1 : 0);
                $all = array_pop($open[0]);
                $plain = $isEscaped ? null : array_pop($open[1]);
                foreach ($all === $plain ? [$all] : [$all, $plain] as $start) {
                    if ($start !== null) {
                        $this->find($source, [$start[0], $at + 1], $added - $start[1], $found);
                    }
                    if ($start !== null && $end > $at + 1) {
                        $this->find($source, [$start[0], $end], $added - $start[1], $found);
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
