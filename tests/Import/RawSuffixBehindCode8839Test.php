<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-021, C2-W-088: imported code never becomes raw content through a `{=name}` in the text behind it.
 */
final class RawSuffixBehindCode8839Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function codeInputs(): array
    {
        return [
            'html' => ['html', '<p><code>&lt;b&gt;</code>{=html}</p>', "`<b>`\\{=html}\n"],
            'html, blank line in the code' => ['html', "<p><code>&lt;b&gt;\n\nx</code>{=html}</p>", "`<b>  x`\\{=html}\n"],
            'html, two code elements' => ['html', '<p><code>a</code><code>&lt;b&gt;</code>{=html}</p>', "`a<b>`\\{=html}\n"],
            'markdown' => ['markdown', "`<b>`{=html}\n", "`<b>`\\{=html}\n"],
            'gfm' => ['gfm', "`<b>`{=html}\n", "`<b>`\\{=html}\n"],
            'djot, escaped brace' => ['djot', "`<b>`\\{=html}\n", "`<b>`\\{=html}\n"],
        ];
    }

    #[DataProvider('codeInputs')]
    public function testCodeStaysCode(string $from, string $input, string $expected): void
    {
        $source = Carve::importDocument($input, ...Opts::import(['from' => $from]))->source;

        $this->assertSame($expected, $source);
        $paragraph = Carve::parse($source)->children[0];
        $this->assertInstanceOf(Paragraph::class, $paragraph);
        $this->assertInstanceOf(Code::class, $paragraph->children[0]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function rawInputs(): array
    {
        return [
            'paragraph' => ["`x`{=a_b}\n"],
            'tight item' => ["- `x`{=a_b}\n"],
            'tight items' => ["- `x`{=ab}\n- y\n"],
            'two spans' => ["- `x`{=x-y} `z`{=html}\n- y\n"],
            'loose items' => ["- `x`{=ab}\n\n- y\n"],
        ];
    }

    #[DataProvider('rawInputs')]
    public function testDjotRawSpanStaysInline(string $input): void
    {
        $this->assertSame($input, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
