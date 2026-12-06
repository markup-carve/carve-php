<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7258: CommonMark import keeps autolink and reference forms (port of carve-js#6046).
 */
final class CommonMarkLinkForms7258Test extends TestCase
{
    private static function fromMarkdown(string $input): string
    {
        return Carve::importDocument($input, ...Opts::import(['from' => 'markdown']))->source;
    }

    public function testKeepsAnAngleUriAutolink(): void
    {
        $result = Carve::importDocument("<https://example.org/0>\n", ...Opts::import(['from' => 'markdown']));
        $this->assertSame("<https://example.org/0>\n", $result->source);
        $this->assertSame([], $result->diagnostics);
    }

    public function testKeepsAFullReferenceAndItsDefinition(): void
    {
        $result = Carve::importDocument("[x][k]\n\n[k]: /u\n", ...Opts::import(['from' => 'markdown']));
        $this->assertSame("[x][k]\n\n[k]: /u\n", $result->source);
        $this->assertSame([], $result->diagnostics);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function siblingShapes(): array
    {
        return [
            'inline siblings' => ["a <https://a.b/c> b [x][k] c\n\n[k]: /u\n"],
            'quote' => ["> <https://a.b/c> [x][k]\n>\n> [k]: /u\n"],
            'list' => ["- <https://a.b/c>\n- [x][k]\n\n[k]: /u \"T\"\n"],
            'email, collapsed and shortcut' => ["mail <user@example.org> and [k][] and [k]\n\n[k]: /u\n"],
            'image' => ["![alt][i]\n\n[i]: /img.png\n"],
            'autolink that needs encoding' => ["[foo<https://example.com/?search=][ref]>\n\n[ref]: /uri\n"],
        ];
    }

    #[DataProvider('siblingShapes')]
    public function testMatchesTheGfmRoute(string $input): void
    {
        $this->assertSame(Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->source, self::fromMarkdown($input));
    }

    public function testKeepsEveryEmptyTitleForm(): void
    {
        foreach (['""', "''", '()'] as $title) {
            $this->assertSame("[x](/u \"\")\n", self::fromMarkdown("[x](/u {$title})\n"));
        }
    }

    public function testReadsLabelsAsCommonMark(): void
    {
        $source = self::fromMarkdown("[~~a~~][k]\n\n[k]: /u\n");
        $this->assertSame("[\\~\\~a~~][k]\n\n[k]: /u\n", $source);
        $this->assertSame('<p><a href="/u">~~a~~</a></p>', Carve::render($source));
    }

    public function testKeepsACaretLabelledReferenceInline(): void
    {
        $source = self::fromMarkdown("see [x][^1] and [^1]\n\n[^1]: /f\n");
        $this->assertSame("see [x](/f) and [\\^1](/f)\n", $source);
        $this->assertSame('<p>see <a href="/f">x</a> and <a href="/f">^1</a></p>', Carve::render($source));
    }
}
