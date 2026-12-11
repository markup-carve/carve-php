<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\CitationForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Citation;
use MarkupCarve\Carve\Ast\Value\BlockExtensionSource;
use MarkupCarve\Carve\Ast\Value\InlineExtensionSource;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\QuoteGlyphs;
use MarkupCarve\Carve\Extension\SmartQuotes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

/**
 * carve#8042 F14, F15: a claim carries the AST form, source and quote types, not arrays or twins of them.
 */
final class TypedClaimRecordsTest extends TestCase
{
    public function testABlockClaimCarriesTheBlockExtensionSourceOfItsNode(): void
    {
        $claims = [];
        $definition = new ExtensionDefinition(
            'media.embed',
            '1',
            matcher: new Matcher(BlockExtensionForm::Fence, 'embed'),
            transform: static function (Claim $claim) use (&$claims): ?Node {
                $claims[] = $claim;

                return null;
            },
        );
        Carve::parse("```embed \"Clip\"\nhttps://example.com/v/1\n```\n", new Options(extensions: [$definition]));

        self::assertCount(1, $claims);
        self::assertSame(BlockExtensionForm::Fence, $claims[0]->form);
        self::assertEquals(
            new BlockExtensionSource(BlockExtensionForm::Fence, 'embed', "https://example.com/v/1\n", 'Clip'),
            $claims[0]->source,
        );
    }

    public function testAnInlineClaimCarriesTheInlineExtensionSourceOfItsNode(): void
    {
        $sources = [];
        $definition = new ExtensionDefinition(
            'shop.sku',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'sku'),
            transform: static function (Claim $claim) use (&$sources): ?Node {
                $sources[] = $claim->source;

                return null;
            },
        );
        Carve::parse(":sku[A-1 *b*]\n", new Options(extensions: [$definition]));

        self::assertEquals([new InlineExtensionSource(InlineExtensionForm::Inline, 'sku', 'A-1 *b*')], $sources);
    }

    public function testAClaimCarriesTheQuoteGlyphsAndApostropheOfTheRender(): void
    {
        $claims = [];
        $definition = new ExtensionDefinition(
            'shop.sku',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'sku'),
            transform: static function (Claim $claim) use (&$claims): ?Node {
                $claims[] = $claim;

                return null;
            },
        );
        Carve::render(":sku[x]\n", new Options(extensions: [SmartQuotes::bundle('de'), $definition]));

        self::assertNotSame([], $claims);
        self::assertEquals(new QuoteGlyphs("\u{201E}", "\u{201C}", "\u{201A}", "\u{2018}"), $claims[0]->quotes);
        self::assertSame("\u{2019}", $claims[0]->apostrophe);
    }

    public function testTheAstCitationModeIsACitationForm(): void
    {
        $citation = new Citation('doe', 'citation', mode: CitationForm::SuppressAuthor);

        self::assertSame('suppress-author', $citation->mode?->value);
    }
}
