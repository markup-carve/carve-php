<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class UrlProbeControlTest extends TestCase
{
    public function testSchemeComparisonIgnoresControlInImageAndListDestinations(): void
    {
        $options = new Options(urlPolicy: new UrlPolicy(deny: ['demo', 'file']));
        $image = '<img src="" alt="alt">';
        $cases = [
            "![alt](De\x12Mo:path611)" => $image,
            "![alt][ref]\n\n[ref]: De\x12Mo:path1561" => $image,
            "[x](ok){imagesrcset=\"De\x12Mo:path4411\"}" => '<p><a href="ok" imagesrcset="">x</a></p>',
        ];
        foreach ($cases as $source => $expected) {
            $result = Carve::renderWithDiagnostics($source, $options);
            self::assertSame($expected, $result->html);
            self::assertCount(1, $result->diagnostics);
            self::assertSame('destination-denied', $result->diagnostics[0]->code->value);
        }
    }
}
