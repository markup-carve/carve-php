<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\SlotCopies;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-022: the typed claim pass gives each unqualified inline extension a claimed body copies into a fallback as the
 * span the renderer writes for it (C2-A-124), with no engine parse.
 */
final class FallbackLoweringTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function lowered(): array
    {
        return [
            'in a paragraph, with attributes' => [
                "::: details \"T\"\nsee :kbd[Ctrl]{.k}\n:::\n",
                '[{"type":"text","value":"see "},'
                . '{"attrs":{"classes":["ext-kbd","k"]},"children":[{"type":"text","value":"Ctrl"}],"type":"span"}]',
            ],
            'nested, in a heading' => [
                "::: details \"T\"\n# Head :a[:b[x]]\n:::\n",
                '[{"type":"text","value":"Head "},{"attrs":{"classes":["ext-a"]},"children":'
                . '[{"attrs":{"classes":["ext-b"]},"children":[{"type":"text","value":"x"}],"type":"span"}],"type":"span"}]',
            ],
        ];
    }

    #[DataProvider('lowered')]
    public function testACoreInlineExtensionInAFallbackIsASpan(string $source, string $inlines): void
    {
        $options = new Options(extensions: Opts::standard('carve.details'));
        $parse = new TypedParse(
            (new OptionsConverter($options))->toInternalFor(['parse', 'resolve']),
            claimPositions: true,
            slotCopies: SlotCopies::Unresolved,
        );
        $json = Carve::encodeTree($parse->parse($source, false)->tree);

        self::assertStringContainsString('"name":"carve.details"', $json);
        self::assertStringContainsString('"children":' . $inlines, $json);
    }

    public function testACoreInlineExtensionInACaptionIsLoweredToo(): void
    {
        $source = "::: details\n``` txt\ncode\n```\n^ Cap :kbd[d]\n:::\n";
        $result = Carve::parseWithDiagnostics($source, new Options(extensions: Opts::standard('carve.details')), false);
        $json = Carve::encodeTree($result->tree);

        self::assertSame([], $result->diagnostics);
        self::assertStringContainsString('"name":"carve.details"', $json);
        $caption = '"caption":{"children":[{"children":[{"type":"text","value":"Cap "},{"attrs":{"classes":["ext-kbd"]}';
        self::assertStringContainsString($caption, $json);
    }
}
