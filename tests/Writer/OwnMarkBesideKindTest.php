<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * markup-carve/carve#7894: a strong whose text holds a star, beside a reported backtick kind (CC-3296).
 */
final class OwnMarkBesideKindTest extends TestCase
{
    public function testTheStarInsideTheStrongKeepsItsBackslash(): void
    {
        foreach (
            [
                "{*\\`x *a**} b\\`\n" => "{*\\`x \\*a**} b\\`\n",
                "![x](i)\n^ {*\\`a *a**} b\\`\n" => "![x](i)\n^ {*\\`a \\*a**} b\\`\n",
                "> {*\\`x *a**} b\\`\n" => "> {*\\`x \\*a**} b\\`\n",
            ] as $source => $expected
        ) {
            self::assertSame($expected, Carve::format($source));
        }
    }

    public function testACaptionTakesEveryBacktickOfTheReportedKind(): void
    {
        $html = "<figure>\n  <img src=\"i\" alt=\"xx\">\n  <figcaption><strong>`a *a*</strong> b`</figcaption>\n</figure>\n"
            . "<p>^ <strong>`a *a*</strong> b`</p>\n";

        self::assertSame(
            "![xx](i)\n^ {*\\`a \\*a**} b\\`\n\n\\^ {*\\`a \\*a**} b\\`\n",
            Carve::importDocument($html)->source,
        );
    }
}
