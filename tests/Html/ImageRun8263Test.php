<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class ImageRun8263Test extends TestCase
{
    public function testHtmlWhitespaceKeepsTheImageRunInOneParagraph(): void
    {
        $image = '<img src="" alt="">';
        foreach (["\r", "\f"] as $space) {
            self::assertSame(
                "<ul>\n  <li><p>{$image}{$image}{$space}</p></li>\n</ul>",
                Carve::render("- ![]()![](){$space}"),
            );
            self::assertStringContainsString(
                "<dd><p>{$image}{$space}{$image}</p></dd>",
                Carve::render(":: term\n: ![](){$space}![]()"),
            );
        }
        self::assertStringNotContainsString('<p>', Carve::render('- ![]()x![]()'));
    }
}
