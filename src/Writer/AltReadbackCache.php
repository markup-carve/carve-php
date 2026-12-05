<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * Read-back answers shared by image trials within one write.
 *
 * @internal
 */
final class AltReadbackCache
{
    /**
     * @var int
     */
    private const LIMIT = 4096;

    /**
     * @var array<string, array<string, bool>>
     */
    private array $answers = [];

    public function get(string $source, string $expected): ?bool
    {
        return $this->answers[$source][$expected] ?? null;
    }

    public function put(string $source, string $expected, bool $answer): bool
    {
        if (count($this->answers) >= self::LIMIT) {
            $this->answers = [];
        }
        $this->answers[$source][$expected] = $answer;

        return $answer;
    }
}
