<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Option\SoftBreak;
use MarkupCarve\Carve\Options;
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

    public function testCheckingTheRunDoesNotReportTheImageTwice(): void
    {
        foreach (["\r", "\f"] as $space) {
            $result = Carve::renderWithDiagnostics("- ![](data:,foo){$space}");
            self::assertCount(1, $result->diagnostics);
            self::assertSame('destination-denied', $result->diagnostics[0]->code->value);
        }
    }

    public function testCommentLinesSuppressBreaksBeforeClassifyingImages(): void
    {
        $options = new Options(softBreak: SoftBreak::Br);
        self::assertStringContainsString('<li><p><img', Carve::render("- ![]()![]()\n  %% foo", $options));
        self::assertStringNotContainsString('<p>', Carve::render("- ![]()\n  ![]()", $options));
    }

    public function testProfileFallbackReportsEachInlineImageOnce(): void
    {
        $options = new Options(profile: RenderProfile::Minimal);
        $result = Carve::renderWithDiagnostics("- ![a](u)\r", $options);
        self::assertCount(1, $result->diagnostics);
        self::assertSame('profile-construct-degraded', $result->diagnostics[0]->code->value);
    }

    public function testCommentLinesAlsoSuppressHardBreaks(): void
    {
        $source = "- ![](a)\f![](b)\\\n  %% foo";
        self::assertStringContainsString('<li><p><img', Carve::render($source));
        self::assertSame(Carve::render($source), Carve::render($source, new Options(softBreak: SoftBreak::Br)));
    }
}
