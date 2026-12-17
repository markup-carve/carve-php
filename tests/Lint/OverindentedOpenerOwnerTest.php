<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * Ports the 0.1.17 assertions of `test/lint-overindented-spaced-thematic-break.test.ts`
 * (carve#7089 owner wording, carve#7090 footnote body warning).
 */
final class OverindentedOpenerOwnerTest extends TestCase
{
    /**
     * @var string
     */
    private const RULE = 'block-opener-overindented';

    /**
     * @var string
     */
    private const SUFFIX = 'and it still opens a thematic break, measured from its own line. '
        . 'Remove the indentation to make the structure explicit, or escape the opener to keep the line as text.';

    public function testDocumentOwnerIsNamedWithItsArticle(): void
    {
        $found = $this->warnings("  ***\n");

        $this->assertCount(1, $found);
        $this->assertSame([2, 5], [$found[0]->range?->startOffset, $found[0]->range?->endOffset]);
        $expected = 'This thematic break is indented 2 columns past the content column of the document, ' . self::SUFFIX;
        $this->assertSame($expected, $found[0]->message);
    }

    public function testThematicBreakInFootnoteBodyIsReported(): void
    {
        $found = $this->warnings("x[^1]\n\n[^1]: n\n\n      ***\n");

        $this->assertCount(1, $found);
        $this->assertSame([22, 25], [$found[0]->range?->startOffset, $found[0]->range?->endOffset]);
        $expected = 'This thematic break is indented 4 columns past the content column of its footnote body, ' . self::SUFFIX;
        $this->assertSame($expected, $found[0]->message);
    }

    public function testFootnoteVariantsMeasureFromTheMarkerColumnPlusTwo(): void
    {
        $openers = [['***', 'thematic break'], ['# H', 'heading'], ['> q', 'quote'], ['| a |', 'table']];
        for ($index = 0; $index < 1000; $index++) {
            $key = 'n' . ($index % 17);
            $spaces = 3 + $index % 8;
            [$opener, $kind] = $openers[$index % count($openers)];
            $attribute = $index % 3 === 0 ? "{.c}\n" : '';
            $source = "x[^{$key}]\n\n{$attribute}[^{$key}]: n\n\n" . str_repeat(' ', $spaces) . $opener . "\n";
            $found = $this->warnings($source);

            $this->assertCount(1, $found, $source);
            $this->assertSame(strrpos($source, $opener), $found[0]->range?->startOffset, $source);
            $past = $spaces - 2;
            $columns = $past === 1 ? 'column' : 'columns';
            $expected = "This {$kind} is indented {$past} {$columns} past the content column of its footnote body";
            $this->assertStringContainsString($expected, $found[0]->message, $source);
        }
    }

    public function testOpenerOnTheMarkerLineUsesTheContentColumn(): void
    {
        $this->assertSame([], $this->warnings("x[^1]\n\n[^1]: > q\n"));
        $this->assertSame([], $this->warnings("x[^1]\n\n[^1]:   > q\n"));
        $this->assertSame([], $this->warnings("{.c}\n[^f]: > x\n"));
        $this->assertSame([], $this->warnings("{.c}\n%% c\n[^f]:  # H\n"));
    }

    public function testDescriptionOwnerIsNamed(): void
    {
        $found = $this->warnings(":: term\n: desc\n\n    ***\n");

        $this->assertCount(1, $found);
        $this->assertStringContainsString('of its description,', $found[0]->message);
    }

    /**
     * @return array<int, \MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function warnings(string $source): array
    {
        $style = Opts::of(['rules' => ['block-opener-overindented' => 'on']]);

        return array_values(array_filter(Carve::lint($source, $style), fn ($d): bool => $d->code->value === self::RULE));
    }
}
