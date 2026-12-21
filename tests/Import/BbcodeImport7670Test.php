<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Import\ImportInputReason;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-076 to C2-T-079: the shared BBCode import (carve#7670), with the outputs of carve-js main.
 */
final class BbcodeImport7670Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function sources(): array
    {
        return [
            'empty' => ['', "\n"],
            'CRLF' => ["a\r\nb", "a\nb\n"],
            'inline kinds' => ['[b]bold[/b] [i]em[/i] [u]under[/u] [s]strike[/s]', "*bold* /em/ {_under_} {~strike~}\n"],
            'nested' => ['[b]a[i]b[/i]c[/b]', "*a{/b/}c*\n"],
            'url value' => ['[url=https://e.test]label[/url]', "[label](https://e.test)\n"],
            'url body' => ['[url]https://e.test[/url]', "[https://e.test](https://e.test)\n"],
            'email' => ['[email]a@b.test[/email]', "[a@b.test](mailto:a@b.test)\n"],
            'image' => ['[img]x.png[/img]', "![](x.png)\n"],
            'image size' => ['[img=100x50]a.png[/img]', "![](a.png)\n"],
            'image size upper' => ['[img=100X50]a.png[/img]', "![](a.png)\n"],
            'image half size' => ['[img=100x]a.png[/img]', "![100x](a.png)\n"],
            'image alt' => ['[img=cover]a.png[/img]', "![cover](a.png)\n"],
            'code' => ['[code=js][b]x[/b][/code]', "```js\n[b]x[/b]\n```\n"],
            'code span' => ['[c][i]x[/i][/c]', "`[i]x[/i]`\n"],
            'quote' => ['[quote=Alice]x[/quote]', "> x\n^ Alice\n"],
            'list' => ['[list][*]a[*]b[/list]', "- a\n- b\n"],
            'ordered list' => ['[list=1][*]a[/list]', ". a\n"],
            'nested list' => [
                "[list]\n[*]outer one\n[list]\n[*]inner\n[/list]\n[*]outer two\n[/list]\n",
                "- outer one\n  - inner\n- outer two\n",
            ],
            'list with a quote' => ['[list][*]a[quote]q[/quote][*]b[/list]', "- a\n\n  > q\n- b\n"],
            'list with paragraphs' => ["[list][*]a\n\nb[*]c[/list]", "- a\n\n  b\n- c\n"],
            'quote in a list' => ['[quote]a[list][*]b[/list][/quote]c', "> a\n>\n> - b\n\nc\n"],
            'table' => ['[table][tr][th]H[/th][/tr][tr][td]x[/td][/tr][/table]', "|= H |\n| x |\n"],
            'styling' => ['[size=2]x[/size] [color=red]x[/color] [font=serif]x[/font]', "x x x\n"],
            'stray closer' => ['no open [/quote] here', "no open [\\/quote] here\n"],
            'stray closer in a tag' => ['[b]x[/i]y[/b]', "*x[\\/i]y*\n"],
            'second closer' => ['[b]x[/b][/b]', "*x*[\\/b]\n"],
            'unclosed opener' => ['[b]x', "[b]x\n"],
            'unknown closer' => ['a[/foo]b', "a[\\/foo]b\n"],
            'unknown tag' => ['[foo]x[/foo]', "x\n"],
            'noparse paragraphs' => ["[noparse]\n- a\n\n\n\n- b\n[/noparse]", "\\- a\n\n\\- b\n"],
            'NUL' => ["a\0b", "a\u{FFFD}b\n"],
            'NUL in code' => ["[code]a\0b[/code]", "```\na\u{FFFD}b\n```\n"],
            'repeated quotes' => ["[quote=Lee]x[/quote]\n\nplain\n\n[quote=Lee]x[/quote]", "> x\n^ Lee\n\nplain\n\n> x\n^ Lee\n"],
            'quote attribution' => ['[quote="Bob;12"]x[/quote]', "> x\n^ Bob #12\n"],
            'quote time' => ['[quote=author=Z time=1600000000 post_id=9]x[/quote]', "> x\n^ Z (2020-09-13) #9\n"],
            'youtube' => [
                "[youtube]a b!*'()~[/youtube]",
                "[https://www.youtube.com/watch?v=a%20b!*\\'()~](https://www.youtube.com/watch?v=a%20b!*'()~)\n",
            ],
            'unicode trim' => ["\u{A0}x\u{A0}", "x\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testSource(string $input, string $expected): void
    {
        $this->assertSame($expected, Carve::importDocument($input, null, new PhpImport(ImportFormat::Bbcode))->source);
    }

    public function testStylingFindingsCarryInputRanges(): void
    {
        $result = Carve::importDocument(
            '[size=2]x[/size] [color=red]y[/color] [font=serif]z[/font]',
            null,
            new PhpImport(ImportFormat::Bbcode),
        );
        $types = array_map(static fn ($d) => $d->foreignType, $result->diagnostics);
        $this->assertSame(['bbcode:size', 'bbcode:color', 'bbcode:font'], $types);
        $ranges = array_map(static fn ($d) => [$d->range?->startOffset, $d->range?->endOffset], $result->diagnostics);
        $this->assertSame([[0, 8], [17, 28], [38, 50]], $ranges);
        $crlf = Carve::importDocument("a\r\n[size=2]x[/size]", null, new PhpImport(ImportFormat::Bbcode));
        $this->assertSame([3, 11], [$crlf->diagnostics[0]->range?->startOffset, $crlf->diagnostics[0]->range?->endOffset]);
    }

    public function testQuoteFieldsAndUnknownTagsAreReported(): void
    {
        $quote = Carve::importDocument('[quote=name=Alice extra=lost]x[/quote]', null, new PhpImport(ImportFormat::Bbcode));
        $this->assertSame("> x\n^ Alice\n", $quote->source);
        $this->assertCount(1, $quote->diagnostics);
        $this->assertSame('import-attribute-dropped', $quote->diagnostics[0]->code->value);
        $this->assertSame('Dropped unsupported quote field extra', $quote->diagnostics[0]->message);
        $this->assertSame([0, 29], [$quote->diagnostics[0]->range?->startOffset, $quote->diagnostics[0]->range?->endOffset]);

        $unknown = Carve::importDocument('[widget]x[/widget]', null, new PhpImport(ImportFormat::Bbcode));
        $this->assertSame('import-element-mapped', $unknown->diagnostics[0]->code->value);
        $this->assertSame('bbcode:widget', $unknown->diagnostics[0]->foreignType);
        $this->assertNull($unknown->diagnostics[0]->range);
    }

    public function testInputByteLimit(): void
    {
        $this->assertSame(
            262144,
            strlen(Carve::importDocument(str_repeat('a', 262144), null, new PhpImport(ImportFormat::Bbcode))->source) - 1,
        );
        try {
            Carve::importDocument(str_repeat('a', 262143) . 'é', null, new PhpImport(ImportFormat::Bbcode));
            $this->fail('an input past the byte limit was accepted');
        } catch (ImportInputError $error) {
            $this->assertSame([ImportFormat::Bbcode, ImportInputReason::InputTooLong], [$error->from, $error->reason]);
            $this->assertSame('BBCode input exceeds maximum length of 262144 bytes (got 262145)', $error->getMessage());
        }
    }

    public function testInvalidUtf8IsRefused(): void
    {
        $this->expectException(ImportInputError::class);
        Carve::importDocument("a\xFFb", null, new PhpImport(ImportFormat::Bbcode));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function htmlOptions(): array
    {
        return [
            'rawHtml' => [['rawHtml' => false]],
            'listTable' => [['listTable' => false]],
            'adapter' => [['adapter' => 'generic']],
            'maxNodes' => [['maxNodes' => 10]],
            'math' => [['math' => true]],
        ];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('htmlOptions')]
    public function testHtmlAndHubOptionsAreRefused(array $options): void
    {
        $this->expectException(CarveOptionError::class);
        Carve::importDocument('x', ...Opts::import(['from' => 'bbcode'] + $options));
    }
}
