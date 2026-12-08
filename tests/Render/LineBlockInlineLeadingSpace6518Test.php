<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LineBlockInlineLeadingSpace6518Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function lines(): array
    {
        return [
            'emphasis after a preceding line' => ['x' . "\n" . '{/ a/} b', "x<br>\n<em> a</em> b"],
            'strong at the first line' => ['{* a*} b', '<strong> a</strong> b'],
            'link at the first line' => ['[ a](u) b', '<a href="u"> a</a> b'],
            'direct line indentation' => [' a', '&nbsp;a'],
            'invisible comment before emphasis' => ['{% invisible %}{/ a/}', '<em> a</em>'],
        ];
    }

    #[DataProvider('lines')]
    public function testLeadingSpaceInAnInlineElement(string $line, string $expected): void
    {
        self::assertSame(
            "<div class=\"line-block\">\n  <p>" . $expected . "</p>\n</div>",
            Carve::render("::: |\n" . $line . "\n:::\n"),
        );
    }
}
