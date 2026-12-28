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
     * add. An escaped bracket counts too: the writer can escape the first one of a citation, and text escapes mostly one of
     * a pair.
     *
     * @var string
     */
    private const TOKENS = '/\\\\[^\r\n[\]]|\[|\](?:\{[^{}\[\]\r\n]*+\})*+|(?:[ \t]++(*SKIP))?(?:\r\n?|\n)[ \t>]*+/';

    /**
     * @var array<string, int> How often the copied sources hold each citation, by its spelling.
     */
    private array $copies = [];

    /**
     * @var array<int, true> The lengths of the spellings.
     */
    private array $lengths = [];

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
        if ($this->copies === []) {
            return [];
        }
        preg_match_all(self::TOKENS, $source, $tokens, PREG_OFFSET_CAPTURE);
        $found = [];
        $open = [];
        $added = 0;
        foreach ($tokens[0] as [$token, $at]) {
            if ($token === '[') {
                $open[] = [$at, $added];
            } elseif ($token[0] !== ']') {
                $added += strlen($token) - strlen($this->spelling($token));
            } elseif ($open !== []) {
                [$start, $before] = array_pop($open);
                foreach (array_unique([$at + 1, $at + strlen($token)]) as $end) {
                    if (!isset($this->lengths[$end - $start - $added + $before])) {
                        continue;
                    }
                    $spelling = $this->spelling(substr($source, $start, $end - $start));
                    if (isset($this->copies[$spelling])) {
                        $found[$spelling][] = [$start, $end];
                    }
                }
            }
        }

        return $found;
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
