<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7116: ports the 0.1.18 test `tests/TestCase/Converter/MarkdownToCarvePreserveIdsTest.php`, as carve-js
 * `import/test/published-heading-ids-7116.test.ts` does. The GFM and Markdown import keeps the anchors of a published
 * page as authored heading ids.
 */
final class PublishedHeadingIds7116Test extends TestCase
{
    public function testWritesADivergentIdAboveTheHeadingAndRendersItAsTheAnchor(): void
    {
        $out = self::source("# Hello World\n", ['legacy-hello']);
        self::assertSame("{#legacy-hello}\n= Hello World\n", $out);
        self::assertSame("<section id=\"legacy-hello\">\n  <h1>Hello World</h1>\n</section>", Carve::render(Opts::doc($out)));
    }

    public function testTakesIdsScrapedFromAPublishedPageOnePerHeading(): void
    {
        self::assertSame(
            "{#hello-world}\n= Hello World\n\n{#api}\n== API\n",
            self::source("# Hello World\n\n## API\n", ['hello-world', 'api']),
        );
        self::assertSame(
            "{#a1}\n= A\n\n> {#b1}\n> = B\n\n- {#c1}\n  = C\n",
            self::source("# A\n\n> # B\n\n- # C\n", ['a1', 'b1', 'c1']),
        );
    }

    public function testWritesNoIdThatTheRendererGeneratesAnyway(): void
    {
        self::assertSame("= Hello World\n", self::source("# Hello World\n", ['Hello-World']));
        self::assertSame("= A\n\n= A\n", self::source("# A\n\n# A\n", ['A', 'A-2']));
    }

    public function testComparesEachPublishedIdWithTheSourceWrittenWithTheIdsAppliedSoFar(): void
    {
        $out = self::source("# A\n\n# A\n", ['custom', 'A-2']);
        self::assertSame("{#custom}\n= A\n\n{#A-2}\n= A\n", $out);
        self::assertSame(
            "<section id=\"custom\">\n  <h1>A</h1>\n</section>\n<section id=\"A-2\">\n  <h1>A</h1>\n</section>",
            Carve::render(Opts::doc($out)),
        );
        self::assertSame("{#x}\n= A\n\n= A\n\n= A\n", self::source("# A\n\n# A\n\n# A\n", ['x', 'A', 'A-2']));
        self::assertSame("= A\n\n= A-2\n\n= A\n", self::source("# A\n\n# A-2\n\n# A\n", ['A', 'A-2', 'A-3']));
    }

    public function testMigratesTheRestOfTheSyntaxAndSkipsAHashLineInAFence(): void
    {
        self::assertSame("{#legacy}\n= Hello\n\nThis is *bold*.\n", self::source("# Hello\n\nThis is **bold**.\n", ['legacy'], 'markdown'));
        self::assertSame(
            "{#legacy}\n= Real Heading\n\n```\n# not a heading\n```\n",
            self::source("# Real Heading\n\n```\n# not a heading\n```\n", ['legacy']),
        );
    }

    public function testRefusesAListOfTheWrongLength(): void
    {
        $this->expectException(ImportInputError::class);
        $this->expectExceptionMessage('preserveHeadingIds gives 1 ids for 2 headings');
        self::source("# One\n\n# Two\n", ['only-one']);
    }

    /**
     * @return array<string, array{string, mixed, string}>
     */
    public static function refusedOptions(): array
    {
        return [
            'an id with a space' => ['gfm', ['bad id'], 'option preserveHeadingIds: not a list of ids'],
            'a string' => ['gfm', 'a', 'option preserveHeadingIds: not a list of ids'],
            'an empty id' => ['markdown', [''], 'option preserveHeadingIds: not a list of ids'],
            'ill-formed UTF-8' => ['gfm', ["bad\xff"], 'option preserveHeadingIds: not a list of ids'],
            'html' => ['html', [], 'option preserveHeadingIds: Markdown, GFM or Djot only'],
        ];
    }

    #[DataProvider('refusedOptions')]
    public function testRefusesABadValueAndAnotherFormat(string $from, mixed $ids, string $message): void
    {
        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage($message);
        Carve::importDocument("# A\n", ...Opts::import(['from' => $from, 'preserveHeadingIds' => $ids]));
    }

    public function testIsOffByDefault(): void
    {
        self::assertSame("= Hello World\n", Carve::importDocument("# Hello World\n", ...Opts::import(['from' => 'gfm']))->source);
    }

    /**
     * @param string $input
     * @param array<string> $ids
     * @param string $from
     */
    private static function source(string $input, array $ids, string $from = 'gfm'): string
    {
        return Carve::importDocument($input, ...Opts::import(['from' => $from, 'preserveHeadingIds' => $ids]))->source;
    }
}
