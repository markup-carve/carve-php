<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * Ports 0.1.14 markdown_underscore_escapes.
 */
final class LoneUnderscorePortTest extends TestCase
{
    public function testCodeAndDestinationsKeepTheirLiteralBackslashes(): void
    {
        $code = '`' . '\\_' . '`';
        self::assertSame($code . "\n", Carve::writeTo('markdown', Carve::parse($code)));
        self::assertSame("[x](a\\\\_b)\n", Carve::writeTo('markdown', Carve::parse('[x](a\\_b)')));
    }

    public function testAnotherInlineValueCanPairAnUnderscore(): void
    {
        $tree = Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [

                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'text', 'value' => '_foo '],
                        ['type' => 'raw_inline', 'format' => 'html', 'value' => 'bar_'],
                    ],
                ],
            ],
        ]));

        self::assertSame("\\_foo bar_\n", Carve::writeTo('markdown', $tree));
    }

    public function testLoneUnderscoresNeedNoMarkdownEscape(): void
    {
        self::assertSame("trailing_\n", Carve::writeTo('markdown', Carve::parse('trailing_')));
        self::assertSame("_leading\n", Carve::writeTo('markdown', Carve::parse('_leading')));
        self::assertSame("\\_paired\\_\n", Carve::writeTo('markdown', Carve::parse('_paired_')));
    }
}
