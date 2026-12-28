<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * C2-W-117: a raw block whose format has no fence is written as text and takes in no block behind it.
 */
final class RawFenceText8919Test extends TestCase
{
    /**
     * @var array{type: string, format: string, value: string}
     */
    private const RAW = ['type' => 'raw_block', 'format' => '=1', 'value' => "a\n"];

    /**
     * @var array{type: string, children: array<array{type: string, value: string}>}
     */
    private const TEXT = ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'b']]];

    /**
     * @var array{type: string, value: string}
     */
    private const CODE = ['type' => 'code_block', 'value' => "a\n"];

    /**
     * @var array{type: string, form: string, value: string}
     */
    private const COMMENT = ['type' => 'comment', 'form' => 'line', 'value' => 'z'];

    /**
     * @return array<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function provideTrees(): array
    {
        $raw = "\\```==1\na\n\\```\n";
        $code = "```\na\n```\n";
        $lost = 'structure-unspellable /children/0';
        $list = [
            'type' => 'list',
            'spacing' => 'tight',
            'marker' => ['kind' => 'bullet', 'char' => '-'],
            'children' => [['type' => 'list_item', 'children' => [self::RAW, self::TEXT, self::CODE]]],
        ];
        $metadata = [

            'type' => 'paragraph',
            'children' => [
                ['type' => 'smart_punctuation', 'kind' => 'em_dash', 'source' => '---', 'glyph' => "\u{2014}"],
                ['type' => 'text', 'value' => 'toml'],
            ],
        ];

        return [
            'before a paragraph and a code block' => [[self::RAW, self::TEXT, self::CODE], "$raw\nb\n\n$code", [$lost]],
            'before a code block' => [[self::RAW, self::CODE], "$raw\n$code", [$lost]],
            'behind a code block' => [
                [self::CODE, self::RAW, self::TEXT],
                "$code\n$raw\nb\n",
                ['structure-unspellable /children/1'],
            ],
            'a code block without a final line feed keeps its own report' => [
                [self::RAW, self::TEXT, ['type' => 'code_block', 'value' => 'a']],
                "$raw\nb\n\n$code",
                [$lost, 'field-unspellable /children/2/value'],
            ],
            'before a comment line' => [[self::RAW, self::COMMENT, self::CODE], "$raw\n%% z\n\n$code", [$lost]],
            'a fence in the value' => [
                [['value' => "```\nx\n"] + self::RAW, self::TEXT, self::CODE],
                "\\`\\`\\`\\`==1\n\\```\nx\n\\`\\`\\`\\`\n\nb\n\n$code",
                [$lost],
            ],
            'metadata, a div fence with a CR and comments in the value' => [
                [['value' => "\n---foo\n:::\r\na {% b\n%% c\n"] + self::RAW, self::TEXT, self::CODE],
                "\\```==1\n\n\\---foo\n\\:::\r\na \\{% b\n\\%% c\n\\```\n\nb\n\n$code",
                [$lost],
            ],
            'the openers behind a blank line in the value' => [
                [
                    ['value' => "\n> q\n\n1. i\n\n[^n]: x\n\n# h\n\np\n"] + self::RAW,
                    ['type' => 'block_quote', 'children' => [self::TEXT]],
                ],
                "\\```==1\n\n\\> q\n\n1\\. i\n\n\\[^n]: x\n\n\\# h\n\np\n\\```\n\n> b\n",
                [$lost],
            ],
            'last in a list, before a paragraph that opens as metadata' => [
                [['children' => [['type' => 'list_item', 'children' => [self::RAW]]]] + $list, $metadata],
                " - \\```==1\n   a\n   \\```\n\n ---toml\n",
                ['structure-unspellable /children/0/children/0/children/0'],
            ],
            'a readable format in a footnote, which keeps its label' => [
                [
                    self::TEXT,
                    [
                        'type' => 'footnote',
                        'key' => 'q',
                        'namespace' => 'footnote',
                        'children' => [['format' => 'a b'] + self::RAW, self::TEXT],
                    ],
                ],
                "b\n\n[^q]: ```=a b\n  a\n  ```\n\n  b\n",
                ['field-unspellable /children/1/children/0/format'],
            ],
            'a readable format with a second line, in a quote' => [
                [['type' => 'block_quote', 'children' => [['format' => "a\n```"] + self::RAW, self::TEXT]]],
                "> ````=a\n> ```\n> a\n> ````\n>\n> b\n",
                ['field-unspellable /children/0/children/0/format'],
            ],
            'a format on two lines' => [
                [['format' => "1\nb"] + self::RAW, self::CODE],
                "\\```=1\nb\na\n\\```\n\n$code",
                [$lost],
            ],
            'an empty format' => [[['format' => ''] + self::RAW, self::CODE], "\\```=\na\n\\```\n\n$code", [$lost]],
            'first in a list item' => [
                [$list],
                "- \\```==1\n  a\n  \\```\n\n  b\n\n  ```\n  a\n  ```\n",
                ['structure-unspellable /children/0/children/0/children/0'],
            ],
            'last in a quote' => [
                [['type' => 'block_quote', 'children' => [self::TEXT, self::RAW]], self::CODE],
                "> b\n>\n> \\```==1\n> a\n> \\```\n\n$code",
                ['structure-unspellable /children/0/children/1'],
            ],
            'a format with a fence' => [[['format' => 'html'] + self::RAW, self::CODE], "```=html\na\n```\n\n$code", []],
        ];
    }

    /**
     * @param array<array<string, mixed>> $children
     * @param string $source
     * @param array<string> $reports
     */
    #[DataProvider('provideTrees')]
    public function testNoBlockIsTakenIn(array $children, string $source, array $reports): void
    {
        $tree = Carve::decodeTree((string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => $children]));
        $written = Carve::writeWithDiagnostics($tree);

        self::assertSame($source, $written->source);
        $found = array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        );
        self::assertSame($reports, $found);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideValues(): array
    {
        return [
            'a run of three' => ["```\n", "<p>````=1\n```\n````</p>"],
            'a run of two' => ["x `` y\n", "<p>```=1\nx `` y\n```</p>"],
            'two runs of three in a line' => ["a ``` b ``` c\n", "<p>```=1\na ``` b ``` c\n```</p>"],
            'an indented line behind a blank one' => ["a\n\n    x\n", "<p>```=1\na</p>\n<p>x\n```</p>"],
            'a run of three in a line' => ["x ``` y\n", "<p>```=1\nx ``` y\n```</p>"],
            'an escaped run' => ["\\` z `\n", "<p>```=1\n` z `\n```</p>"],
            'line comments' => ["```js\n%% gone\nx %% gone\n", "<p>```=1\n```js\n%% gone\nx %% gone\n```</p>"],
            'a braced comment' => ["a {% b %} c\n", "<p>```=1\na {% b %} c\n```</p>"],
        ];
    }

    #[DataProvider('provideValues')]
    public function testTheValueStaysText(string $value, string $html): void
    {
        $children = [['format' => '1', 'value' => $value] + self::RAW];
        $tree = Carve::decodeTree((string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => $children]));

        self::assertSame($html, trim(Carve::render(Carve::writeWithDiagnostics($tree)->source)));
    }

    #[RunInSeparateProcess]
    public function testAFailedSearchLosesNoValueSilently(): void
    {
        $children = [['format' => '1'] + self::RAW, self::TEXT];
        $tree = Carve::decodeTree((string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => $children]));
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '5');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Backtrack limit exhausted');
        Carve::writeWithDiagnostics($tree);
    }
}
