<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HtmlLineBlockTrailingDrop7412Test extends TestCase
{
    /**
     * The opening line-block carrier.
     *
     * @var string
     */
    private const OPEN = '<div class="line-block" data-carve-line-block="">';

    public function testBreakBeforeDroppedCommentIsLastHardBreak(): void
    {
        $result = Carve::importDocument(self::OPEN . '<p>z<br><!--c--></p></div>', ...Opts::import(['from' => 'html']));

        self::assertSame("::: |\nz\\\n:::\n", $result->source);
        self::assertSame([['import-element-dropped', '#comment', 57, 65]], self::entries($result->diagnostics));
    }

    /**
     * @return array<string, array{string, array<string>}>
     */
    public static function trailingDropProvider(): array
    {
        return [
            'comment and space' => ['<br><!--c--> ', ['#comment']],
            'space and comment' => ['<br> <!--c-->', ['#comment']],
            'two comments' => ['<br><!--a--><!--b-->', ['#comment', '#comment']],
            'wbr' => ['<br><wbr>', ['wbr']],
            'meta' => ['<br><meta>', ['meta']],
            'raw span' => ['<br><span data-carve-raw="html">x</span>', ['span']],
        ];
    }

    /**
     * @param string $tail
     * @param array<string> $dropped
     *
     * @return void
     */
    #[DataProvider('trailingDropProvider')]
    public function testBreakBeforeOnlyDroppedNodesIsLastHardBreak(string $tail, array $dropped): void
    {
        $result = Carve::importDocument(self::OPEN . '<p>z' . $tail . '</p></div>', ...Opts::import(['from' => 'html']));

        self::assertSame("::: |\nz\\\n:::\n", $result->source);
        self::assertSame($dropped, array_map(static fn (array $entry): string => (string)$entry[1], self::entries($result->diagnostics)));
    }

    public function testCommentKeptWithRawHtmlIsNextLine(): void
    {
        $result = Carve::importDocument(self::OPEN . '<p>z<br><!--c--></p></div>', ...Opts::import(['from' => 'html', 'rawHtml' => true]));

        self::assertSame("::: |\nz\n`<!--c-->`{=html}\n:::\n", $result->source);
    }

    public function testSnippetCarrierOnDroppedElementStaysNextLine(): void
    {
        $html = self::OPEN . '<p>z<br><wbr data-carve-snippet="1:inline:$x"></p></div>';

        self::assertSame("::: |\nz\n{{ \$x }}\n:::\n", Carve::importDocument($html, ...Opts::import(['from' => 'html']))->source);
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<array{string, string|null, int|null, int|null}>
     */
    private static function entries(array $diagnostics): array
    {
        return array_map(
            static fn ($entry): array => [$entry->code->value, $entry->foreignType, $entry->range?->startOffset, $entry->range?->endOffset],
            $diagnostics,
        );
    }
}
