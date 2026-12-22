<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Block\OutlineSink;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8511, C2-A-082: the comment between a quote and its caption is a child of the quote, also when the
 * quote has closed before the comment line.
 */
final class ClosedQuoteCaptionCommentTest extends TestCase
{
    /**
     * @return array<string, array{string, array<string>, string}>
     */
    public static function sources(): array
    {
        return [
            'marked quote, open fence' => ["> ```\n%% k\n^ c\n", ['code_block', 'comment'], "> ```\n> ```\n> %% k\n^ c\n"],
            'quote fence' => ["::: >\nx\n:::\n%% k\n^ c\n", ['paragraph', 'comment'], "::: >\nx\n\n%% k\n:::\n^ c\n"],
            'quote fence, two comments' => [
                "::: >\nx\n:::\n%% k\n%% l\n^ c\n", ['paragraph', 'comment', 'comment'], "::: >\nx\n\n%% k\n%% l\n:::\n^ c\n",
            ],
            'empty quote fence' => ["::: >\n:::\n%% k\n^ c\n", ['comment'], "::: >\n%% k\n:::\n^ c\n"],
        ];
    }

    /**
     * @param string $source
     * @param array<string> $children
     * @param string $formatted
     */
    #[DataProvider('sources')]
    public function testTheCommentIsAChildOfTheQuote(string $source, array $children, string $formatted): void
    {
        $tree = self::tree($source);

        $this->assertSame(['block_quote'], array_column($tree['children'], 'type'));
        $this->assertSame($children, array_column($tree['children'][0]['children'], 'type'));
        $this->assertArrayHasKey('caption', $tree['children'][0]);
        $this->assertSame($formatted, Carve::format($source));
        $this->assertSame($formatted, Carve::format($formatted));
        $this->assertSame(Carve::render($source), Carve::render($formatted));
    }

    public function testADivAroundTheQuoteEndsBelowTheCaption(): void
    {
        $source = ":::: note\n::: >\nx\n:::\n%% k\n^ c\n";
        $div = self::tree($source)['children'][0];

        $this->assertSame(['block_quote'], array_column($div['children'], 'type'));
        $this->assertSame($div['children'][0]['pos']['endOffset'], $div['pos']['endOffset']);
    }

    public function testACommentWithoutACaptionStaysASibling(): void
    {
        $tree = self::tree("::: >\nx\n:::\n%% k\n");

        $this->assertSame(['block_quote', 'comment'], array_column($tree['children'], 'type'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function repeated(): array
    {
        return ['no comment' => ["> x\n^ c\n\n"], 'comment' => ["> ```\n%% k\n^ c\n\n"]];
    }

    #[DataProvider('repeated')]
    public function testManyCaptionedQuotesParseInLinearTime(string $quote): void
    {
        $small = str_repeat($quote, 1000);
        $large = str_repeat($quote, 8000);

        foreach ([Carve::parse(...), OutlineSink::read(...)] as $read) {
            $excess = Linearity::excess(static fn () => $read($small), static fn () => $read($large), 8, 1);
            $this->assertLessThanOrEqual(Linearity::LIMIT, $excess);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function tree(string $source): array
    {
        return json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);
    }
}
