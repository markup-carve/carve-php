<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7720 ruling B: under `strictLosses` an HTML or BBCode library import with an unallowed loss refuses with
 * `CarveRenderError` and returns no tree or source (C2-T-006, C2-T-040, C2-M-082, C2-T-079).
 */
final class StrictLossRefusal7720Test extends TestCase
{
    /**
     * @return array<string, array{string, array<string, mixed>, array<string>}>
     */
    public static function refusals(): array
    {
        return [
            'importer loss' => ['<p onclick="x()">a</p>', [], ['import-attribute-dropped']],
            'writer loss' => ['<p><img data-src="x.png" alt="A"></p>', [], ['image-src-unknown']],
            'loss past maxLosses' => ['<p onclick="x()">a</p><p onclick="y()">b</p>', ['maxLosses' => 0], []],
            'one of two codes allowed' => [
                '<p onclick="x()"><a href="javascript:x">t</a></p>',
                ['allowLosses' => ['import-attribute-dropped']],
                ['import-destination-denied'],
            ],
            'BBCode' => ['[url=javascript:x]a[/url]', ['from' => 'bbcode'], ['import-destination-denied']],
        ];
    }

    /**
     * @param string $input
     * @param array<string, mixed> $options
     * @param array<string> $codes
     */
    #[DataProvider('refusals')]
    public function testRefusesWithTheLosses(string $input, array $options, array $codes): void
    {
        try {
            Carve::importDocument($input, ...Opts::import(['strictLosses' => true] + $options));
            $this->fail('expected CarveRenderError');
        } catch (CarveRenderError $error) {
            $this->assertSame($codes, array_map(static fn ($d): string => $d->code->value, $error->diagnostics));
            foreach ($error->diagnostics as $diagnostic) {
                $this->assertSame('error', $diagnostic->severity->value);
            }
        }
    }

    public function testImportHtmlRefusesToo(): void
    {
        $this->expectException(CarveRenderError::class);
        Carve::importDocument('<p onclick="x()">a</p>', ...Opts::import(['strictLosses' => true]));
    }

    public function testWithoutStrictLossesTheResultReturns(): void
    {
        $result = Carve::importDocument('<p onclick="x()">a</p>');
        $this->assertSame("a\n", $result->source);
        $this->assertSame(['import-attribute-dropped'], $result->codes());
    }

    public function testAnAllowedLossDoesNotRefuse(): void
    {
        $result = Carve::importDocument('[url=javascript:x]a[/url]', ...Opts::import([
            'from' => 'bbcode',
            'strictLosses' => true,
            'allowLosses' => ['import-destination-denied'],
        ]));
        $this->assertSame("a\n", $result->source);
    }

    public function testAHubFormatKeepsTheErrorSeverityResult(): void
    {
        $result = Carve::importDocument("[a](javascript:x)\n", ...Opts::import(['from' => 'markdown', 'strictLosses' => true]));
        $this->assertSame('error', $result->diagnostics[0]->severity->value);
    }
}
