<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\CodeCallouts;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\Glossary;
use MarkupCarve\Carve\Extension\IndexTerms;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeErrorReason;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-022: the fallback of a qualified extension contains no extension node at any depth.
 */
final class FallbackExtension7693Test extends TestCase
{
    /**
     * @var string
     */
    private const TEXT = '{"type":"text","value":"x"}';

    /**
     * @var string
     */
    private const CORE = '{"type":"inline_extension","name":"wiki","children":[' . self::TEXT . ']}';

    /**
     * @return array<string, array{string, string}>
     */
    public static function refused(): array
    {
        $span = '{"type":"span","children":[%s]}';
        $qualified = self::inline(self::TEXT);

        return [
            'qualified in a span' => [
                self::paragraph(self::inline(sprintf($span, $qualified))),
                '/children/0/children/0/fallback/0/children/0',
            ],
            'unqualified in a span' => [
                self::paragraph(self::inline(sprintf($span, self::TEXT . ',' . self::CORE))),
                '/children/0/children/0/fallback/0/children/1',
            ],
            'two spans down' => [
                self::paragraph(self::inline(sprintf($span, sprintf($span, self::CORE)))),
                '/children/0/children/0/fallback/0/children/0/children/0',
            ],
            'in a paragraph of a block fallback' => [
                self::block(self::paragraph(self::CORE)),
                '/children/0/fallback/0/children/0',
            ],
        ];
    }

    #[DataProvider('refused')]
    public function testRefusesAnExtensionInAFallback(string $block, string $path): void
    {
        foreach ([Carve::decodeTree(...), Carve::validateTree(...)] as $read) {
            try {
                $read(self::document($block));
                self::fail('The tree was accepted.');
            } catch (CarveTreeError $error) {
                self::assertSame($path, $error->path);
                self::assertSame(TreeErrorReason::InvalidExtension, $error->reason);
            }
        }
    }

    /**
     * An extension beside a fallback, and one below the children of an extension, stay valid.
     */
    public function testAcceptsExtensionsOutsideAFallback(): void
    {
        $nested = '{"type":"inline_extension","name":"wiki","children":[' . self::CORE . ']}';
        $tree = Carve::decodeTree(self::document(self::paragraph(self::inline(self::TEXT) . ',' . $nested)));

        self::assertCount(1, $tree->children);
    }

    /**
     * The transforms that copy content into a fallback give each extension in it in its core form; the reader check would
     * drop their node otherwise.
     */
    #[TestWith(["= The :index[t] h\n", 'carve.toc', '<li><a href="#The-h">The <span class="ext-index">t</span> h</a></li>'])]
    #[TestWith(["::: toc \":term[On] page\"\nBody :index[b].\n:::\n\n= The :index[t] h\n", 'carve.tocPlacement', '<li><a href="#The-h">'])]
    public function testGivesTheFallbackOfATransformAsCoreContent(string $source, string $extension, string $html): void
    {
        self::assertStringContainsString($html, Carve::render($source, Opts::of(['extensions' => [$extension]])));
    }

    public function testGivesTheFallbacksOfCodeCalloutsAsCoreContent(): void
    {
        $source = "```\nfoo()  <1>\n```\n^ Listing :index[c]\n\n"
            . "<1> the :kbd[one]{#ok .k} call :term[t]{#i .k lang=de}\n";
        $bundle = Bundle::merge(CodeCallouts::bundle(), Glossary::bundle());
        $html = Carve::renderWithDocumentTransforms($source, $bundle->transforms(), new Options(extensions: [$bundle]))->html;

        self::assertStringContainsString('<b class="callout" data-callout="1">1</b>', $html);
        self::assertStringContainsString('<ol class="callouts"><li value="1">the ', $html);

        $fallbacks = new Options(extensions: [$bundle->withoutRenderers()]);
        $html = Carve::renderWithDocumentTransforms($source, $bundle->transforms(), $fallbacks)->html;

        self::assertStringContainsString('Listing <span class="ext-index">c</span>', $html);
        self::assertStringContainsString('the <span id="ok" class="ext-kbd k">one</span> call ', $html);
        self::assertStringContainsString('call <span id="i" class="k" lang="de">t</span></p>', $html);
    }

    /**
     * C2-X-035: the element around the fallback carries the attributes of a claimed block.
     */
    public function testKeepsTheAttributesOfABlockInAFallback(): void
    {
        $source = "::: toc\n{#d .k}\n:::: details \"T\"\nBody.\n::::\n:::\n\n= H\n";
        $bundle = Bundle::merge(Details::bundle(), Name::TocPlacement->create());
        $options = new Options(extensions: [$bundle->withoutRenderers()]);
        $html = Carve::renderWithDocumentTransforms($source, $bundle->transforms(), $options)->html;

        self::assertMatchesRegularExpression('~<div id="d" class="k">\s*<p>.*T.*</p>\s*<p>Body\.</p>~s', $html);
    }

    /**
     * C2-X-082: only a claimed fence gives its attributes to the figure; a block around one keeps its own element.
     */
    public function testKeepsTheAttributesOfAFigureInAClaimedBlock(): void
    {
        $source = "::: toc\n{#d}\n:::: details\n{#f}\n```\nx\n```\n^ C\n::::\n:::\n\n= H\n";
        $bundle = Bundle::merge(Details::bundle(), Name::TocPlacement->create());
        $options = new Options(extensions: [$bundle->withoutRenderers()]);
        $html = Carve::renderWithDocumentTransforms($source, $bundle->transforms(), $options)->html;

        self::assertMatchesRegularExpression('~<div id="d">\s*<figure id="f">~', $html);
    }

    public function testKeepsTheDirectionOfAnExtensionInAFallback(): void
    {
        $source = "::: toc\n:term[t] :kbd[k]\n:::\n\n= H\n";
        $bundle = Bundle::merge(Glossary::bundle(), Name::TocPlacement->create());
        $options = new Options(extensions: [$bundle->withoutRenderers()]);
        $json = Carve::encodeTree(Carve::parse($source, $options, false));
        $json = str_replace('"type":"inline_extension"', '"dir":"rtl","type":"inline_extension"', $json);
        $html = Carve::renderWithDocumentTransforms(Carve::decodeTree($json), $bundle->transforms(), $options)->html;

        self::assertStringContainsString('<span dir="rtl">t</span> <span class="ext-kbd" dir="rtl">k</span>', $html);
    }

    /**
     * The caption of a code block is copied with it into the fallback of the directive around it.
     */
    #[TestWith(['glossary'])]
    #[TestWith(['index'])]
    public function testGivesTheFallbackOfADirectiveAsCoreContent(string $directive): void
    {
        $source = "::: $directive\n```\ncode\n```\n^ C :kbd[a]\n:::\n";
        $bundle = Bundle::merge(Glossary::bundle(), IndexTerms::bundle());
        $result = Carve::renderWithDocumentTransforms($source, $bundle->transforms(), new Options(extensions: [$bundle]));

        self::assertStringContainsString('<div class="' . $directive . '">', $result->html);
        self::assertSame([], $result->diagnostics);
    }

    private static function paragraph(string $children): string
    {
        return '{"type":"paragraph","children":[' . $children . ']}';
    }

    private static function inline(string $fallback): string
    {
        return '{"type":"inline_extension","name":"a.b","version":"1","props":{"k":"v"},"children":[],"fallback":[' . $fallback . ']}';
    }

    private static function block(string $fallback): string
    {
        return '{"type":"block_extension","name":"a.b","version":"1","props":{"k":"v"},"children":[],"fallback":[' . $fallback . ']}';
    }

    private static function document(string $block): string
    {
        return '{"type":"document","astVersion":"3.0","extensions":[{"name":"a.b","version":"1","required":false,"slots":[]}],'
            . '"children":[' . $block . ']}';
    }
}
