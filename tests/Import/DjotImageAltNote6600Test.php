<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotImageAltNote6600Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function images(): iterable
    {
        yield 'plain note' => ['![Chart[^1]](chart.png)', '![Chart](chart.png)'];
        yield 'nested emphasis' => ['![*Chart*[^1]](chart.png)', '![Chart](chart.png)'];
        yield 'trailing text' => ['![Chart[^1] end](chart.png)', '![Chart end](chart.png)'];
        yield 'escaped literal' => ['![Chart\\[^1]](chart.png)', '![Chart[^1]](chart.png)'];
    }

    #[DataProvider('images')]
    public function testImageAltSkipsNoteReferences(string $image, string $expected): void
    {
        $source = Carve::importDocument("See $image\n\n[^1]: Source.\n", ...Opts::import(['from' => 'djot']))->source;
        self::assertSame("See $expected\n\n[^1]: Source.\n", $source);
    }

    public function testEscapedPunctuationInNoteLabelStaysVisible(): void
    {
        $source = Carve::importDocument('![T[^a\\[b]c]](/i)', ...Opts::import(['from' => 'djot']))->source;
        self::assertSame("![Ta\\\\[bc]](/i)\n", $source);
    }
}
