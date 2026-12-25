<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-003, C2-I-002: the indentation of a line in a braced comment is not content, whatever container holds it. A lazy
 * line ends the paragraph, so its own prefix says nothing about that indentation (carve-js#5716).
 */
final class CommentIndentAboveLazyLineTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sources(): iterable
    {
        $tail = '\\' . "`/[\n. {\n `/";

        yield 'an ordered item in a quote' => ["> 3) {%\n%}$tail", "> 3) {%\n>     %}$tail\n"];
        yield 'a bullet item in a quote' => ["> - {%\n%}$tail", "> - {%\n>    %}$tail\n"];
        yield 'a nested quote' => ["> > 3) {%\n%}$tail", "> > 3) {%\n> >     %}$tail\n"];
        yield 'a wide indentation' => ["> - {%\n>            a%}$tail", "> - {%\n>   a%}$tail\n"];
        yield 'a task box' => ["> - [ ] {%\n>            a%}$tail", "> - [ ] {%\n>   a%}$tail\n"];
        yield 'a footnote' => ["[^a]: {%\n            a%}$tail", "[^a]: {%\n  a%}$tail\n"];
        yield 'item attributes' => ["> - {.k} {%\n>            a%}$tail", "> - {.k} {%\n>   a%}$tail\n"];
    }

    #[DataProvider('sources')]
    public function testTheCommentLineKeepsItsPlace(string $source, string $expected): void
    {
        $written = Carve::formatWithDiagnostics($source);

        self::assertSame([$expected, []], [$written->source, $written->diagnostics]);
        self::assertSame($expected, Carve::format($expected));
    }
}
