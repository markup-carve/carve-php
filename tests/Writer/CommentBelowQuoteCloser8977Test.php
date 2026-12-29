<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-024, C2-A-082: a comment between the closer of a quote fence and its caption leaves the blocks of the quote in
 * their canonical spelling (carve#8977).
 */
final class CommentBelowQuoteCloser8977Test extends TestCase
{
    #[DataProvider('quotes')]
    public function testTheQuoteIsWrittenCanonically(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source);

        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
        self::assertSame($expected, Carve::format($expected));
        self::assertSame(Carve::render($source), Carve::render($expected));
    }

    /**
     * C2-B-137: no caption reaches across a region marker line or an attribute line, so an edited comment that is written
     * as one stays inside the fence.
     */
    #[DataProvider('editedComments')]
    public function testAnEditedCommentKeepsTheCaption(string $value, string $attrs): void
    {
        $read = Carve::parseWithLayout("::: >\n- x\n:::\n%% k\n^ c\n");
        $json = str_replace('"value":"k"', '"value":' . json_encode($value) . $attrs, Carve::encodeTree($read->tree));
        $result = Carve::writeWithDiagnostics(Carve::decodeTree($json), null, $read->layout);

        self::assertStringEndsWith("\n:::\n^ c\n", $result->source);
        self::assertStringContainsString('<figcaption>c</figcaption>', Carve::render($result->source));
        self::assertNotSame([], $result->diagnostics);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function editedComments(): iterable
    {
        yield 'a region marker behind a trimmed space' => ['#endregion ', ''];

        yield 'a region marker behind a line feed' => ["#region\nr", ''];

        yield 'a region marker in front of a CR' => ["#endregion\r", ''];

        yield 'attributes' => ['k', ',"attrs":{"id":"i"}'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function quotes(): iterable
    {
        yield 'the lazy line of the ticket' => [
            "::: >\n- x\n\"v\"} and \"v\"\n:::\n%% k\n^ c\n",
            "::: >\n- x\n  \"v\"} and \"v\"\n:::\n%% k\n^ c\n",
        ];

        yield 'two comments below a nested list' => [
            "::: >\n- - x\ny\n:::\n%% k\n%% m\n^ c\n",
            "::: >\n- - x\n    y\n:::\n%% k\n%% m\n^ c\n",
        ];

        yield 'a description' => [
            "::: >\n:: t\n: x\ny\n:::\n%% k\n^ c\n",
            "::: >\n:: t\n: x\n  y\n:::\n%% k\n^ c\n",
        ];

        yield 'a fence inside a quote with marks' => [
            "> ::: >\n> - x\n> y\n> :::\n> %% k\n> ^ c\n",
            "> ::: >\n> - x\n>   y\n> :::\n> %% k\n> ^ c\n",
        ];

        yield 'an ordered item with an overindented block' => [
            "::: >\n1. x\ny\n\n   z\n     q\n:::\n%% k\n^ c\n",
            "::: >\n1. x\n   y\n\n   z\n   q\n:::\n%% k\n^ c\n",
        ];

        yield 'a comment behind a paragraph stays inside the fence' => [
            "::: >\ny\n:::\n%% k\n^ c\n",
            "::: >\ny\n\n%% k\n:::\n^ c\n",
        ];
    }
}
