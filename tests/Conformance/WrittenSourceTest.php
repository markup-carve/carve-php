<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Conformance;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\WrittenSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-166 (markup-carve/carve#8737): which other backslashes a written source may hold.
 */
final class WrittenSourceTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function sources(): array
    {
        return [
            'one more backslash in a repair' => ["\\*x*\n", "\\*x\\*\n", true],
            'the other mark of the pair' => ["\\*x*\n", "*x\\*\n", true],
            'one backslash less in a repair' => ["[\\[x\\[^](u)\n", "[\\[x[^](u)\n", true],
            'a needless backslash' => ["a (b)\n", "a \\(b)\n", false],
            'a needless backslash beside a code span' => ["a `\\*` b!\n", "a `\\*` b\\!\n", false],
            'a needless backslash beside a literal one' => ["a \\\\* b!\n", "a \\\\* b\\!\n", false],
            'a needless backslash beside another paragraph' => ["\\*x*\n\na (b)\n", "\\*x*\n\na \\(b)\n", false],
            'a needless backslash beside another list item' => ["- \\*x*\n- a (b)\n", "- \\*x*\n- a \\(b)\n", false],
            'a needless backslash above a comment line' => ["a (b)\n%% \\*\n", "a \\(b)\n%% \\*\n", false],
            'backticks in two paragraphs' => ["a ` *x\\*\n\nb `\n", "a ` \\*x*\n\nb `\n", true],
            'an escape in a link destination' => ["[x](a\\)b) a \\(b)\n", "[x](a\\)b) a (b)\n", false],
            'an escape in an attribute value' => ["[x]{k=\"a\\\"b\"} a \\(b)\n", "[x]{k=\"a\\\"b\"} a (b)\n", false],
            'two paragraphs of a quote' => ["> \\*x*\n>\n> a \\(b)\n", "> \\*x*\n>\n> a (b)\n", false],
            'a stated escape left out' => ["a \\(b)\n", "a (b)\n", false],
            'a stated escape left out beside a repair' => ["\\*x*\n\na \\(b)\n", "\\*x*\n\na (b)\n", false],
            'another tree' => ["\\*x*\n", "*x*\n", false],
            'other bytes' => ["\\*x*\n", "\\*x* \n", false],
        ];
    }

    #[DataProvider('sources')]
    public function testConforms(string $expected, string $written, bool $conforms): void
    {
        $this->assertSame($conforms, self::keeping()->conforms($expected, $written, true));
    }

    public function testAnOutputThatASecondFormatChangesFails(): void
    {
        $this->assertSame("\\*x*\n", Carve::format("\\*x\\*\n"));
        $this->assertFalse(WrittenSource::ofEngine()->conforms("\\*x*\n", "\\*x\\*\n", true));
    }

    public function testAParseWarningIsNoLoss(): void
    {
        $warned = "*x\\*\n\n{#x}\na\n\n{#x}\nb\n";
        $result = Carve::formatWithDiagnostics($warned);
        $this->assertNotSame([], $result->diagnostics);
        $this->assertSame([], WrittenSource::losses($result->diagnostics));
        $this->assertTrue(WrittenSource::ofEngine()->conforms($warned, $result->source, true));
    }

    public function testADifferentLossFails(): void
    {
        $this->assertFalse(self::keeping()->conforms("\\*x*\n", "\\*x\\*\n", false));
        $this->assertTrue(self::keeping()->conforms("\\*x*\n", "\\*x*\n", false), 'the same bytes leave the losses to their own check');
    }

    /**
     * An engine whose `fmt` keeps the backslashes under test, as one that writes them does.
     */
    private static function keeping(): WrittenSource
    {
        $tree = static fn (string $source): array => json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);

        return new WrittenSource(
            static fn (string $source): bool => true,
            static fn (string $a, string $b): bool => TreeEquality::equal($tree($a), $tree($b)),
        );
    }
}
