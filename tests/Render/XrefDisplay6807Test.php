<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class XrefDisplay6807Test extends TestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function readinessCases(): array
    {
        $json = file_get_contents(__DIR__ . '/../fixtures/xref-display-6807.json');
        $cases = json_decode((string)$json, true, 512, JSON_THROW_ON_ERROR)['cases'];
        $out = [];
        foreach ($cases as $case) {
            $out[$case['id']] = [$case];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('readinessCases')]
    public function testReadinessCase(array $case): void
    {
        $html = Carve::renderWithDiagnostics(Opts::doc($case['tree']), ...Opts::render($case['options']))->html;
        self::assertSame($case['expected']['html'], $html);
    }

    public function testRenderOptionIsRefusedByParse(): void
    {
        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('not read by this call');
        Carve::parse('text', Opts::of(['xrefDisplay' => true]));
    }
}
