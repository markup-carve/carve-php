<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * Standalone read-back helpers for callers outside a writer session.
 *
 * @internal
 */
final class ReadbackRound
{
    /**
     * @param string $source
     * @param array<string, mixed> $options
     * @param bool $keep
     *
     * @return array<string, mixed>
     */
    public static function read(string $source, array $options = [], bool $keep = false): array
    {
        $compare = new CompareSession(new TextWriteContext());

        return $compare->tree($compare->read($source, $options, $keep));
    }

    /**
     * @param array{source: string, text: array<int, int>, paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>} $candidate
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $options
     * @param string|null $expectedPrint
     *
     * @return array<string, mixed>
     */
    public static function inspect(array $candidate, array $expected, array $options = [], ?string $expectedPrint = null): array
    {
        return (new CompareSession(new TextWriteContext()))->inspect($candidate, $expected, $options, $expectedPrint);
    }
}
