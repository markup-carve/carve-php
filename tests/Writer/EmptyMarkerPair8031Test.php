<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117, C2-W-124: the items behind a marker that holds only a CR read back as lines of one paragraph, so the marks of
 * two items must not pair there (carve-php#8031).
 */
final class EmptyMarkerPair8031Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, list<string>}> The input, its write and the losses without `children`.
     */
    public static function inputs(): iterable
    {
        $marker = ['structure-unspellable /0/0/0/0'];

        yield 'backticks' => ["- \r\r\n- `a\n- b`\n", "- \r\n- \\`a\n- b`\n", $marker];
        yield 'runs of backticks' => ["- \r\r\n- ``a\n- b``\n", "- \r\n- \\``a\n- b``\n", $marker];
        yield 'backticks around an item' => ["- \r\r\n- `a\n- b\n- c`\n", "- \r\n- \\`a\n- b\n- c`\n", $marker];
        yield 'an ordered list' => ["1. \r\r\n2. `a\n3. b`\n", "1. \r\n2. \\`a\n3. b`\n", $marker];
        yield 'a quote' => ["> - \r\r\n> - `a\n> - b`\n", "> - \r\n> - \\`a\n> - b`\n", ['structure-unspellable /0/0/0/0/0']];
        yield 'strong marks' => ["- \r\r\n- *a\n- b*\n", "- \r\n- \\*a\n- b*\n", $marker];
        yield 'emphasis marks' => ["- \r\r\n- /a\n- b/\n", "- \r\n- \\/a\n- b/\n", $marker];
        yield 'braced marks' => ["- \r\r\n- {+a\n- b+}\n", "- \r\n- \\{+a\n- b+}\n", $marker];
        yield 'a link' => ["- \r\r\n- [a\n- b](u)\n", "- \r\n- \\[a\n- b](u)\n", $marker];
        yield 'one backtick' => ["- \r\r\n- `a\n", "- \r\n- `a\n", $marker];
        yield 'an opener that pairs with nothing' => ["- \r\r\n- <a\n- b>\n", "- \r\n- <a\n- b>\n", $marker];
        yield 'a code span' => ["- \r\r\n- `a`\n- b`\n", "- \r\n- `a`\n- b`\n", $marker];
    }

    /**
     * @param string $input
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('inputs')]
    public function testKeepsMarksOfTwoItemsApart(string $input, string $source, array $losses): void
    {
        $written = Carve::formatWithDiagnostics($input);

        self::assertSame($source, $written->source);
        self::assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . str_replace('/children', '', (string)$entry->path),
            $written->diagnostics,
        ));
    }
}
