<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * C2-I-118, C2-W-088: which `[` the rounds of a kind rescue ask for and which they pass over, by the text around them.
 *
 * @internal
 */
final class BracketRounds
{
    /**
     * @var array<string, true>
     */
    private array $asked = [];

    /**
     * @var array<string, true>
     */
    private array $passed = [];

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Escape> The brackets of the round before the next one.
     */
    private array $latest = [];

    private ?BracketLines $lines = null;

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function __construct(private readonly WriterState $w, private readonly array $group)
    {
    }

    public function lines(): BracketLines
    {
        return $this->lines ??= new BracketLines($this->w, $this->group);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $escapes
     *
     * @return array<int, array<int, true>> The offsets by the id of their text.
     */
    public static function places(array $escapes): array
    {
        $places = [];
        foreach ($escapes as $escape) {
            $places[spl_object_id($escape->node)][$escape->at] = true;
        }

        return $places;
    }

    /**
     * Goes on behind a jump that placed the round `$latest` last.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $latest
     */
    public function restart(array $latest): void
    {
        $this->latest = $latest;
    }

    public function add(Check $failed): void
    {
        $asked = [];
        if ($failed->forms === [] && $failed->retracted === []) {
            foreach ($failed->escapes as $escape) {
                if (($escape->node->value[$escape->at] ?? '') === Atom::OPEN) {
                    $asked[] = $escape;
                    $this->asked[$this->lines()->look($escape)] = true;
                }
            }
        }
        $places = self::places($asked);
        $stops = self::places($this->latest);
        foreach ($asked === [] ? [] : $this->latest as $earlier) {
            $this->passOver($earlier, $stops, $places);
        }
        $this->latest = $asked;
    }

    /**
     * Notes the brackets that stayed bare between `$earlier` and the next one asked for.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Escape $earlier
     * @param array<int, array<int, true>> $stops
     * @param array<int, array<int, true>> $asked
     */
    private function passOver(Escape $earlier, array $stops, array $asked): void
    {
        $between = [];
        foreach ($this->lines()->behind($earlier, $stops) as $place) {
            if (isset($asked[spl_object_id($place->node)][$place->at])) {
                $this->passed += $between;

                return;
            }
            $between[$this->lines()->look($place)] = true;
        }
    }

    /**
     * `$opener` and the brackets that the rounds after it ask for: those of its text before `$end` and of the texts
     * behind it, up to one of `$stops`. One that looks like a bracket the rounds passed over is left out, and one that
     * looks like neither ends the run (carve#8702).
     *
     * @param \MarkupCarve\Carve\Writer\Check\Escape $opener
     * @param int $end
     * @param array<int, array<int, true>> $stops
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function run(Escape $opener, int $end, array $stops): array
    {
        $run = [$opener];
        foreach ($this->lines()->behind($opener, $stops) as $place) {
            $look = $this->lines()->look($place);
            $asked = isset($this->asked[$look]);
            if (($place->node === $opener->node && $place->at >= $end) || $asked === isset($this->passed[$look])) {
                break;
            }
            if ($asked) {
                $run[] = $place;
            }
        }

        return $run;
    }
}
