<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Import\HtmlImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CSS comments in the clipboard cleanup (C2-M-102), and the snippet copies and clipboard markers beside them.
 */
final class ClipboardComments8687Test extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function cases(): array
    {
        $cases = json_decode((string)file_get_contents(__DIR__ . '/clipboard-comments-8687.json'), true, flags: JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($cases as $case) {
            $out[$case['adapter'] . ': ' . $case['name']] = [$case['adapter'], $case['html'], $case['expected']];
        }

        return $out;
    }

    #[DataProvider('cases')]
    public function testSource(string $adapter, string $html, string $expected): void
    {
        self::assertSame($expected, HtmlImporter::import($html, ['adapter' => $adapter])->source);
    }
}
