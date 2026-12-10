<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\IncludeSite;
use MarkupCarve\Carve\Generated\Option\Includes;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Includes expand on the typed parse; each expanded file is a definition scope of its own (C2-N-053, C2-N-055).
 */
final class TypedIncludeExpansionTest extends TestCase
{
    public function testTypedParseTakesAnIncludeResolver(): void
    {
        $parse = new TypedParse((new OptionsConverter(self::options([])))->toInternalFor(['parse', 'resolve']));

        self::assertTrue($parse->takes());
        self::assertTrue($parse->takesLayout());
    }

    public function testSelectedLinesCountInTheIncludedFile(): void
    {
        $doc = Carve::parse("{{ a.crv @lines:3-4 }}\n", self::options(['a.crv' => "skip\n\n> q\n^ Cap\n"]));
        $quote = self::include($doc, 0)->children[0] ?? null;

        self::assertInstanceOf(BlockQuote::class, $quote);
        self::assertSame('a.crv', $quote->pos?->file);
        self::assertSame(6, $quote->pos->startOffset);
        // C2-N-069: the caption lies in the included file too.
        self::assertSame('a.crv', $quote->caption?->pos?->file);
        self::assertSame(10, $quote->caption->pos->startOffset);
    }

    public function testTheEngineFallbackAlsoPlacesCaptionsInTheFile(): void
    {
        // A section include still takes the engine parse, whose expander now moves caption ranges as well.
        $doc = Carve::parse("{{ a.crv #s }}\n", self::options(['a.crv' => "\u{FEFF}x\n\n{#s}\n> q\n^ Cap\n"]));
        $quote = self::include($doc, 0)->children[0] ?? null;

        self::assertInstanceOf(BlockQuote::class, $quote);
        self::assertSame('a.crv', $quote->caption?->pos?->file);
        self::assertSame(15, $quote->caption->pos->startOffset);
    }

    public function testAReferenceResolvesInItsOwnIncludeFirst(): void
    {
        $doc = Carve::parse(
            "[x]\n\n{{ a.crv }}\n\n[x]: /main\n",
            self::options(['a.crv' => "[x]\n\n[x]: /inner\n"]),
        );
        $outer = $doc->children[0];
        $inner = self::include($doc, 1)->children[0] ?? null;

        self::assertInstanceOf(Paragraph::class, $outer);
        self::assertInstanceOf(Paragraph::class, $inner);
        self::assertInstanceOf(Link::class, $outer->children[0]);
        self::assertInstanceOf(Link::class, $inner->children[0]);
        self::assertSame('/main', $outer->children[0]->href);
        self::assertSame('/inner', $inner->children[0]->href);
    }

    public function testAClampedShiftReportsInTheIncludedFile(): void
    {
        $result = Carve::parseWithDiagnostics("{{ a.crv @shift:5 }}\n", self::options(['a.crv' => "### Deep\n"]));
        $heading = self::include($result->tree, 0)->children[0] ?? null;

        self::assertInstanceOf(Heading::class, $heading);
        self::assertSame(6, $heading->level);
        self::assertCount(1, $result->diagnostics);
        self::assertSame('include-heading-clamp', $result->diagnostics[0]->code);
        self::assertSame('a.crv', $result->diagnostics[0]->file);
        self::assertEquals([new IncludeSite(null, new ByteRange(0, 20))], $result->diagnostics[0]->includedBy);
    }

    public function testADuplicateIdAfterAByteOrderMarkRangesInTheFile(): void
    {
        $result = Carve::parseWithDiagnostics("{{ a.crv }}\n", self::options(['a.crv' => "\u{FEFF}{#d}\n# A\n\n{#d}\n# B\n"]));

        self::assertCount(1, $result->diagnostics);
        self::assertSame('duplicate-id', $result->diagnostics[0]->code);
        self::assertSame([14, 16], [$result->diagnostics[0]->range?->startOffset, $result->diagnostics[0]->range?->endOffset]);
    }

    public function testDuplicateSnippetsCountAcrossIncludedFiles(): void
    {
        $source = "{\$v}: Main\n\n{{ a.crv }}\n\n{{ a.crv @lines:3-3 }}\n";
        $options = self::options(['a.crv' => "{\$v}: A\n\n{\$w}: W\n"]);
        // The typed parse reads it itself: no include fallback to the engine.
        $parsed = (new TypedParse((new OptionsConverter($options))->toInternalFor(['parse', 'resolve'])))->parse($source, true);

        self::assertSame(
            ['/children/1/children/0', '/children/2/children/0', '/children/2/children/1'],
            array_map(static fn (Diagnostic $entry): ?string => $entry->path, $parsed->diagnostics),
        );
        self::assertSame(['duplicate-snippet'], array_values(array_unique(array_map(
            static fn (Diagnostic $entry): string => $entry->code,
            $parsed->diagnostics,
        ))));
    }

    public function testASectionIncludeTakesItsBlocksAndTheOutsideDefinitions(): void
    {
        $source = "{{ a.crv #X }}\n\n{{ a.crv #Y }}\n";
        $options = self::options(['a.crv' => "# Intro\n\n## X\n\nsee [r]\n\n## Y\n\n{#b}\nlast\n\n[r]: /r\n"]);
        $parsed = (new TypedParse((new OptionsConverter($options))->toInternalFor(['parse', 'resolve'])))->parse($source, false);
        $first = self::include($parsed->tree, 0)->children ?? [];
        $paragraph = $first[1] ?? null;

        self::assertCount(3, $first);
        self::assertInstanceOf(Heading::class, $first[0]);
        self::assertInstanceOf(Paragraph::class, $paragraph);
        self::assertInstanceOf(Link::class, $paragraph->children[1]);
        self::assertSame('/r', $paragraph->children[1]->href);
        self::assertSame([], $parsed->diagnostics);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string>}>
     */
    public static function engineShapes(): array
    {
        return [
            'nested include' => ["{{ b.crv }}\n", ['b.crv' => "# B\n\n{{ a.crv }}\n", 'a.crv' => "# A\n\nx[^1]\n\n[^1]: n\n"]],
            'cycle' => ["{{ c.crv }}\n", ['c.crv' => "{{ c.crv }}\n"]],
            'missing file' => ["> {{ none.crv }}\n", []],
            'code include' => ["{{ a.js @code:js @lines:2-2 }}\n", ['a.js' => "one\ntwo\n"]],
            'footnotes across files' => ["x[^n] {{ a.crv }}\n\n{{ a.crv }}\n\n[^n]: main\n", ['a.crv' => "y[^n]\n\n[^n]: inner\n"]],
            'heading ids across files' => ["# A\n\n{{ a.crv }}\n", ['a.crv' => "# A\n\n[A]\n"]],
            'snippets across files' => ["{\$v}: Main\n\n{{ a.crv }}\n", ['a.crv' => "{\$v}: A\n\nuse {{ \$v }}\n"]],
            'section by block id in a list' => ["- {{ a.crv #b }}\n", ['a.crv' => "## X\n\n- item\n\n  {#b}\n  text [^1]\n\n[^1]: n\n"]],
            'section by generated heading id' => [
                "# Top\n\n{{ a.crv #Second @shift:auto }}\n",
                ['a.crv' => "# First\n\n# Second\n\n## Sub\n\n# Third\n"],
            ],
            'section of a file with findings' => ["{{ a.crv #s }}\n", ['a.crv' => "{#s}\n# S\n\n```js\nx\n"]],
            'delimited include' => ["{table .c}\n{{ a.csv @code:csv }}\n", ['a.csv' => "Name,Price\nA,1\nB,2\n"]],
            'delimited include with rows and named columns' => [
                "{table header-rows=1 footer-rows=1}\n{{ a.csv @code:csv @rows:2-2 @cols:\"Price,Name\" }}\n",
                ['a.csv' => "Name,Price\nA,1\nB,2\nC,3\n"],
            ],
            'delimited include padding a short record' => [
                "{table}\n{{ a.csv @code:csv @cols:\"Price,Name\" }}\n",
                ['a.csv' => "Name,Price\nshort\nB,2\n"],
            ],
            'delimited include by line range' => [
                "{table header-rows=0}\n{{ a.tsv @code:tsv @lines:2-3 @cols:2-2 }}\n",
                ['a.tsv' => "\u{FEFF}Name\tPrice\r\nA\t1\r\nB\t2\r\nC\t3\r\n"],
            ],
            'delimited include by region' => [
                "{table}\n{{ a.csv @code:csv @region:r }}\n",
                ['a.csv' => "Name,Price\n# region r\nA,1\n# endregion r\nB,2\n"],
            ],
            'delimited include with open quoting' => ["> {table}\n> {{ a.csv @code:csv }}\n", ['a.csv' => "Name,\"Price\nA,1\n"]],
            'delimited include past its rows' => ["{table}\n{{ a.csv @code:csv @rows:4-4 }}\n", ['a.csv' => "H\na\n"]],
            'captioned delimited include' => [
                "> {#t table}\n> {{ a.csv @code:csv }}\n> ^ Table #: Plans^[n] [s]{#q}\n",
                ['a.csv' => "Name,Price\nA,1\n"],
            ],
            'captioned code include' => ["- {{ a.js @code:js }}\n  ^ Listing #: x [r]\n\n[r]: /r\n", ['a.js' => "one\n"]],
            'delimited include with duplicate columns' => [
                "{table}\n{{ a.csv @code:csv @cols:\"Price,Price\" }}\n",
                ['a.csv' => "Name,Price\nA,1\n"],
            ],
        ];
    }

    /**
     * @param string $source
     * @param array<string, string> $files
     */
    #[DataProvider('engineShapes')]
    public function testTypedParseMatchesTheEngineParse(string $source, array $files): void
    {
        $options = self::options($files);
        $typed = Carve::parseWithDiagnostics($source, $options);
        $engine = EngineOracleFixture::load('TypedIncludeExpansionTest/engine')['parse ' . $this->dataName()];

        self::assertSame($engine['tree'], Carve::encodeTree($typed->tree));
        self::assertSame($engine['diagnostics'], json_decode((string)json_encode($typed->diagnostics), true));
    }

    /**
     * C2-N-031 to C2-N-034: a delimited include expands on the typed parse, so its render takes the readonly nodes.
     */
    public function testADelimitedIncludeRendersFromTheTypedParse(): void
    {
        $source = "{table}\n{{ a.csv @code:csv @rows:3-3 }}\n";
        $options = self::options(['a.csv' => "Name,Price\nA,1\nB,2\n"]);

        self::assertSame(
            "<table>\n  <thead>\n    <tr><th scope=\"col\">Name</th><th scope=\"col\">Price</th></tr>\n  </thead>\n  <tbody>\n"
                . "    <tr><td>B</td><td>2</td></tr>\n  </tbody>\n</table>",
            (new ReadonlyHtml())->ofSource($source, $options, false)?->html,
        );
    }

    /**
     * C2-N-072, C2-N-074: the table or code block of a captioned include carries the numbered copy of the caption, and
     * the render takes the readonly nodes.
     */
    public function testACaptionedIncludeRendersItsCopyFromTheTypedParse(): void
    {
        $source = "| a |\n^ Table #: first\n\n{table}\n{{ a.csv @code:csv }}\n^ Table #: Plans^[n]\n\n{{ a.js @code }}\n^ Listing #: x\n";
        $options = self::options(['a.csv' => "Name\nA\n", 'a.js' => "one\n"]);
        $html = (new ReadonlyHtml())->ofSource($source, $options, false)?->html;

        self::assertNotNull($html);
        self::assertStringContainsString('<caption>Table 2: Plans<a id="fnref1"', $html);
        self::assertStringContainsString('<figcaption>Listing 1: x</figcaption>', $html);
        self::assertSame(EngineOracleFixture::load('TypedIncludeExpansionTest/engine')['captioned include'], $html);
    }

    /**
     * C2-N-053, C2-H-087: each expanded file is a definition scope of its own, so a mark takes the note its own file
     * defines, and the render takes the readonly nodes.
     */
    public function testANoteInAnIncludedFileRendersFromTheTypedParse(): void
    {
        $source = "a[^n]\n\n{{ n.crv }}\n\n[^n]: main\n";
        $options = self::options(['n.crv' => "x[^n]\n\n[^n]: inner\n"]);
        $html = (new ReadonlyHtml())->ofSource($source, $options, false)?->html;

        self::assertNotNull($html);
        self::assertStringContainsString('<p>main<a href="#fnref1"', $html);
        self::assertStringContainsString('<p>inner<a href="#fnref2"', $html);
    }

    /**
     * C2-N-090, C2-N-092: a definition registers where it stands, in an expanded include too, and a use in an included
     * file takes the first definition of its name; the render takes the readonly nodes.
     */
    public function testSnippetsAcrossIncludedFilesRenderFromTheTypedParse(): void
    {
        $source = "{\$v}: Main\n\n{{ part.crv }}\n\nB {{ \$w }}\n";
        $options = self::options(['part.crv' => "{\$w}: Inner\n\nA {{ \$v }}\n"]);

        self::assertSame("<p>A Main</p>\n<p>B Inner</p>", (new ReadonlyHtml())->ofSource($source, $options, false)?->html);
    }

    private static function include(Document $doc, int $at): IncludeNode
    {
        $node = $doc->children[$at];
        self::assertInstanceOf(IncludeNode::class, $node);

        return $node;
    }

    /**
     * @param array<string, string> $files
     */
    private static function options(array $files): Options
    {
        return new Options(includes: new Includes(
            resolver: static fn (IncludeRequest $request): IncludeResponse => isset($files[$request->path])
                ? new IncludeResponse($files[$request->path], $request->path) : new IncludeResponse(failure: IncludeFailure::NotFound),
        ));
    }
}
