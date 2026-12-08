<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TypedSources;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #6891: released blocks make their node once, and a plain-text content freezes without a scanner node. The typed
 * tree stays the one the engine parse reads.
 */
final class TypedShortBlocksTest extends TestCase
{
    /**
     * @var list<string>
     */
    private const BLOCKS = [
        'P N',
        '> P N',
        '- P N',
        '1. P N',
        '{start=4}' . "\n" . '3) P N',
        '> - > P N',
        '> - > {#idN}' . "\n" . '>   > P N',
        '- [x] P N' . "\n" . '  - P',
        ': term N' . "\n" . '  P',
        '{.c lang=de}' . "\n" . '> P N',
        'P N' . "\n" . '^ caption N',
        '# P N',
        '| P | N |',
        '::: hardbreaks' . "\n" . 'P' . "\n" . 'N' . "\n" . ':::',
    ];

    /**
     * @var list<string>
     */
    private const CONTENTS = [
        'plain text',
        'trailing blanks  ',
        "tab\t",
        "it's -- odd...",
        'HTML here',
        'a *strong* b',
        "nul\0byte",
        "bad\xC3(",
        'ümlaut',
    ];

    /**
     * @var list<string>
     */
    private const TAILS = ['', "\n*[HTML]: Hyper Text\n", "\n[^n]: note\n"];

    /**
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        $sources = [];
        foreach (self::BLOCKS as $b => $block) {
            foreach (self::CONTENTS as $c => $content) {
                foreach (self::TAILS as $t => $tail) {
                    $blocks = [];
                    foreach ([1, 2, 3] as $n) {
                        $blocks[] = str_replace(['P', 'N'], [$content, (string)$n], $block);
                    }
                    $sources["block $b content $c tail $t"] = [implode("\n\n", $blocks) . "\n" . $tail];
                }
            }
        }

        return $sources;
    }

    #[DataProvider('sources')]
    public function testTypedParseMatchesTheEngineParse(string $source): void
    {
        $engine = TypedSources::typed(Engine::parseWithDiagnostics($source)->tree, $source);

        self::assertSame(Carve::encodeTree($engine), Carve::encodeTree(Carve::parse($source)));
    }

    #[DataProvider('sources')]
    public function testTypedParseWithoutPositionsMatchesTheEngineParse(string $source): void
    {
        $engine = TypedSources::typed(Engine::parseWithDiagnostics($source)->tree, null);

        self::assertSame(Carve::encodeTree($engine), Carve::encodeTree(Carve::parse($source, positions: false)));
    }
}
