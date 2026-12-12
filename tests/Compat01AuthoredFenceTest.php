<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Compat01AuthoredFenceTest extends TestCase
{
    /**
     * Preserved 0.1 fixture rows with complete HTML expectations.
     *
     * @return array<string, array{string, string}>
     */
    public static function preservedRows(): array
    {
        $rows = json_decode(
            (string)file_get_contents(__DIR__ . '/fixtures/compat01-authored-fence-preserved.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $cases = [];
        foreach ($rows as $row) {
            $cases[$row['id']] = [$row['source'], $row['html']];
        }

        return $cases;
    }

    #[DataProvider('preservedRows')]
    public function testCompleteHtml(string $source, string $expected): void
    {
        $actual = preg_replace('/>\s+</', '><', Carve::render($source));
        self::assertSame(
            str_replace('&nbsp;', "\u{00a0}", $expected),
            str_replace('&nbsp;', "\u{00a0}", trim((string)$actual)),
        );
        $restored = Carve::decodeTree(Carve::encodeTree(Carve::parse($source)));
        $restoredHtml = preg_replace('/>\s+</', '><', Carve::render($restored));
        self::assertSame(
            str_replace('&nbsp;', "\u{00a0}", $expected),
            str_replace('&nbsp;', "\u{00a0}", trim((string)$restoredHtml)),
        );
    }
}
