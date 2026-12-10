<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7902 (C2-W-022, C2-A-074): a braced comment whose value starts with a line break takes no space after `{%`.
 */
final class BracedCommentLineBreak7902Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function provideSources(): array
    {
        return [
            'paragraph' => ["a {%\nb%}\n", "a {%\nb %}\n"],
            'quote' => ["> a {%\n>%}\n", "> a {%\n> > %}\n"],
            'value on the opener line keeps its space' => ["a {% b\nc %}\n", "a {% b\nc %}\n"],
        ];
    }

    #[DataProvider('provideSources')]
    public function testFormatWritesNoLineEndSpace(string $source, string $expected): void
    {
        $first = Carve::format($source);
        $this->assertSame($expected, $first);
        $this->assertSame($first, Carve::format($first));
    }

    /**
     * The carve-js proptest finding; only the line end and stability are pinned here.
     */
    public function testProptestFindingIsStable(): void
    {
        $first = Carve::format("> /{=\\`{//`{%\n>%}\n");
        $this->assertStringContainsString("`{%\n> > %}\n", $first);
        $this->assertSame($first, Carve::format($first));
    }
}
