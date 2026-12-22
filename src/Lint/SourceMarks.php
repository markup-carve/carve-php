<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * The places of the marks in a content that end an atom or a label, each found once for all questions.
 *
 * @internal
 */
final class SourceMarks
{
    /**
     * A line that a comment fills.
     *
     * @var string
     */
    private const COMMENT_LINE = 'line';

    /**
     * @var array<string, list<int>>|null
     */
    private ?array $places = null;

    /**
     * @var list<int>|null
     */
    private ?array $closes = null;

    /**
     * @var list<int>
     */
    private array $comments = [];

    public function __construct(private readonly string $source)
    {
    }

    /**
     * The first closer of an atom from a byte on, or null where a line that a comment fills comes first: no atom crosses
     * one.
     */
    public function atomClose(string $closer, int $from): ?int
    {
        $places = $this->places ??= $this->atomPlaces();
        $at = $this->next($places[$closer] ?? [], $from);
        $wall = $this->next($places[self::COMMENT_LINE] ?? [], $from);

        return $at !== null && ($wall === null || $at < $wall) ? $at : null;
    }

    /**
     * C2-I-076, C2-I-077: the first `]` from a byte on that closes a label, or null where a line comment comes first.
     */
    public function labelClose(int $from): ?int
    {
        if ($this->closes === null) {
            $this->closes = [];
            for ($at = LabelEnds::nextClose($this->source, 0); $at !== null; $at = LabelEnds::nextClose($this->source, $at + 1)) {
                $this->closes[] = $at;
            }
            $this->comments = array_values(array_filter(
                $this->placesOf('%%'),
                fn (int $at): bool => preg_match('/\G(?<=[ \t\n]|\xC2\xA0)/', $this->source, $match, 0, $at) === 1,
            ));
        }
        $at = $this->next($this->closes, $from);
        $comment = $this->next($this->comments, $from);

        return $at !== null && ($comment === null || $at < $comment) ? $at : null;
    }

    /**
     * @return array<string, list<int>>
     */
    private function atomPlaces(): array
    {
        $places = ['%}' => $this->placesOf('%}'), '#}' => $this->placesOf('#}'), self::COMMENT_LINE => []];
        $at = strpos($this->source, '`');
        while ($at !== false) {
            $run = strspn($this->source, '`', $at);
            $places[str_repeat('`', $run)][] = $at;
            $at = strpos($this->source, '`', $at + $run);
        }
        $line = 0;
        while ($line !== false) {
            $line += strspn($this->source, " \t>\n", $line);
            if (substr_compare($this->source, '%%', $line, 2) === 0) {
                $places[self::COMMENT_LINE][] = $line;
            }
            $line = strpos($this->source, "\n", $line);
        }

        return $places;
    }

    /**
     * @return list<int>
     */
    private function placesOf(string $mark): array
    {
        $places = [];
        for ($at = strpos($this->source, $mark); $at !== false; $at = strpos($this->source, $mark, $at + 1)) {
            $places[] = $at;
        }

        return $places;
    }

    /**
     * The first of the sorted places from a byte on.
     *
     * @param list<int> $places
     * @param int $from
     */
    private function next(array $places, int $from): ?int
    {
        [$low, $high] = [0, count($places)];
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($places[$middle] < $from) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $places[$low] ?? null;
    }
}
