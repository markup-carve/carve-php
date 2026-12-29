<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The codes, kinds and signs of `CharacterRun`s one behind the other, as strings, so that any part of them has a digest.
 *
 * @internal
 */
final class RunSpelling
{
    private string $codes = '';

    /**
     * One digit for each code.
     */
    private string $kinds = '';

    private string $signs = '';

    public function append(CharacterRun $run): void
    {
        $this->codes .= $run->codes === [] ? '' : implode(' ', $run->codes) . ' ';
        $this->kinds .= implode('', $run->kinds);
        $kinds = $run->signKinds();
        $this->signs .= $kinds === [] ? '' : implode(' ', $kinds) . ' ';
    }

    /**
     * @param int $mark `CharacterRun::WRAPPER_START` or `CharacterRun::WRAPPER_END`.
     */
    public function appendMark(int $mark): void
    {
        $this->codes .= $mark . ' ';
        $this->kinds .= CharacterRun::OTHER;
    }

    public function length(): int
    {
        return strlen($this->kinds);
    }

    /**
     * The place behind the last run.
     *
     * @return array{int, int, int}
     */
    public function end(): array
    {
        return [strlen($this->codes), strlen($this->kinds), strlen($this->signs)];
    }

    /**
     * @param array{int, int, int} $from
     * @param array{int, int, int} $to
     */
    public function digest(array $from, array $to): string
    {
        return hash('xxh128', implode('|', [
            substr($this->codes, $from[0], $to[0] - $from[0]),
            substr($this->kinds, $from[1], $to[1] - $from[1]),
            substr($this->signs, $from[2], $to[2] - $from[2]),
        ]));
    }
}
