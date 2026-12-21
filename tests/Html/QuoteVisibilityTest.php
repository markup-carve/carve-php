<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class QuoteVisibilityTest extends TestCase
{
    public function testEmptyDegradedBlocksLeaveOneVisibleParagraph(): void
    {
        $options = new Options(profile: RenderProfile::Comment);
        $empty = "> :::\n> :::\n";
        foreach (["> x\n" . $empty, $empty . "> x\n"] as $source) {
            foreach ([$source, Carve::parse($source)] as $input) {
                $result = Carve::renderWithDiagnostics($input, $options);
                self::assertSame('<blockquote><p>x</p></blockquote>', $result->html);
                self::assertSame(['profile-construct-degraded'], $result->codes());
            }
        }
    }

    public function testEachSurvivingParagraphCounts(): void
    {
        $options = new Options(profile: RenderProfile::Comment);
        $source = "> x\n> :::\n> y\n> :::\n";
        $expected = "<blockquote>\n  <p>x</p>\n  <p>y</p>\n</blockquote>";
        self::assertSame($expected, Carve::render($source, $options));
        self::assertSame($expected, Carve::render(Carve::parse($source), $options));
    }
}
