<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7872, CC-3429 to CC-3431 (C2-W-088 kind rescue): three `</#x>` texts are written without loss. carve-php has
 * no Stage B fallback yet (carve#6579); when it lands, its kind rescue must keep these bytes.
 */
final class KindRescue7872Test extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function provideTrees(): array
    {
        $text = static fn (string $value): array => [['type' => 'text', 'value' => $value]];
        $paragraph = static fn (string $value): array => ['type' => 'paragraph', 'children' => $text($value)];

        return [
            'CC-3429 paragraph' => [$paragraph('</#a> </#b> </#c>'), '\\<\\/\\#a> \\<\\/\\#b> \\<\\/\\#c>' . "\n"],
            'CC-3430 between words' => [
                $paragraph('x </#a> y </#b> z </#c>'),
                'x \\<\\/\\#a> y \\<\\/\\#b> z \\<\\/\\#c>' . "\n",
            ],
            'CC-3431 heading' => [
                ['type' => 'heading', 'level' => 2, 'children' => $text('</#a> </#b> </#c>')],
                '== \\<\\/\\#a> \\<\\/\\#b> \\<\\/\\#c>' . "\n",
            ],
            'block quote' => [
                ['type' => 'block_quote', 'children' => [$paragraph('</#a> </#b> </#c>')]],
                '> \\<\\/\\#a> \\<\\/\\#b> \\<\\/\\#c>' . "\n",
            ],
            'four texts, other sigil' => [
                $paragraph('</@a> </@b> </@c> </@d>'),
                '<\\/\\@a> <\\/\\@b> <\\/\\@c> <\\/\\@d>' . "\n",
            ],
        ];
    }

    /**
     * @param array<string, mixed> $block
     * @param string $expected
     */
    #[DataProvider('provideTrees')]
    public function testTreeWritesWithoutLoss(array $block, string $expected): void
    {
        $result = Carve::writeWithDiagnostics(Opts::doc(['type' => 'document', 'astVersion' => '3.0', 'children' => [$block]]));

        $this->assertSame([], $result->diagnostics);
        WrittenAs::assert($expected, $result->source);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideHtml(): array
    {
        return [
            'ticket-carve-7872' => [
                '<p>&lt;/#a&gt; &lt;/#b&gt; &lt;/#c&gt;</p>',
                '\\<\\/\\#a> \\<\\/\\#b> \\<\\/\\#c>' . "\n",
            ],
            'ticket-carve-7872-words' => [
                '<p>x &lt;/#a&gt; y &lt;/#b&gt; z &lt;/#c&gt;</p>',
                'x \\<\\/\\#a> y \\<\\/\\#b> z \\<\\/\\#c>' . "\n",
            ],
        ];
    }

    #[DataProvider('provideHtml')]
    public function testHtmlImportWritesWithoutLoss(string $html, string $expected): void
    {
        $result = Carve::importDocument($html);

        $this->assertSame([], $result->codes());
        WrittenAs::assert($expected, $result->source);
    }
}
