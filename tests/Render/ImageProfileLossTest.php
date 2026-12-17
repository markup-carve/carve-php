<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class ImageProfileLossTest extends TestCase
{
    public function testTightListReportsEachDegradedImageOnce(): void
    {
        $options = new Options(profile: RenderProfile::Comment, maxLosses: 1);
        $source = "- ![a](b)\n";
        foreach ([$source, Carve::parse($source)] as $input) {
            $result = Carve::renderWithDiagnostics($input, $options);
            self::assertSame("<ul>\n  <li>[img: a]</li>\n</ul>", $result->html);
            self::assertCount(1, $result->diagnostics);
            self::assertSame('profile-construct-degraded', $result->diagnostics[0]->code->value);
            self::assertSame(0, $result->suppressedDiagnostics);
        }
        $two = Carve::renderWithDiagnostics($source . "- ![c](d)\n", $options);
        self::assertSame(1, $two->suppressedDiagnostics);
    }
}
