<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The codes, kinds and signs of a `CharacterRun` as strings, which join faster than its lists.
 *
 * @internal
 */
final readonly class RunSpelling
{
    private function __construct(
        private int $length,
        private string $codes,
        private string $kinds,
        private string $signs,
    ) {
    }

    public static function of(CharacterRun $run): self
    {
        return new self(
            count($run->codes),
            self::joined($run->codes),
            implode('', $run->kinds),
            self::joined($run->signKinds()),
        );
    }

    /**
     * The run of a wrapper that is not lost around `$parts`, null past the bounds of a run or with a part past them.
     *
     * @param list<self|null> $parts
     */
    public static function wrapped(array $parts): ?self
    {
        $length = 2;
        [$codes, $kinds, $signs] = [[], [], []];
        foreach ($parts as $part) {
            $length += $part->length ?? CharacterRun::MAX_LENGTH;
            if ($part === null || $length > CharacterRun::MAX_LENGTH) {
                return null;
            }
            $codes[] = $part->codes;
            $kinds[] = $part->kinds;
            $signs[] = $part->signs;
        }

        return new self(
            $length,
            CharacterRun::WRAPPER_START . ' ' . implode('', $codes) . CharacterRun::WRAPPER_END . ' ',
            CharacterRun::OTHER . implode('', $kinds) . CharacterRun::OTHER,
            implode('', $signs),
        );
    }

    public function digest(): string
    {
        return hash('xxh128', $this->codes . '|' . $this->kinds . '|' . $this->signs);
    }

    /**
     * @param array<int, int|string> $values
     */
    private static function joined(array $values): string
    {
        return $values === [] ? '' : implode(' ', $values) . ' ';
    }
}
