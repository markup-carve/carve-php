<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\CodeCallouts;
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

    public function testGivesTheFallbackOfACalloutListAsCoreContent(): void
    {
        $bundle = CodeCallouts::bundle();
        $html = Carve::renderWithDocumentTransforms(
            "```\nfoo()  <1>\n```\n\n<1> the :index[t] call\n",
            $bundle->transforms(),
            new Options(extensions: [$bundle]),
        )->html;

        self::assertStringContainsString('<ol class="callouts"><li value="1">the <span class="ext-index">t</span> call</li></ol>', $html);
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
