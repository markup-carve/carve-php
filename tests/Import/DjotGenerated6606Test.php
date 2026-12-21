<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class DjotGenerated6606Test extends TestCase
{
    public function testPercentInsideIdRefusesTheAttributeRun(): void
    {
        $this->assertSame("{\\#a%b}\n\\# T\n", self::fromDjot("{#a%b}\n# T\n"));
        $this->assertSame("{\\#ab%c}\n\\# T\n", self::fromDjot("{#ab%c}\n# T\n"));
        $this->assertSame("{\\#a%b} [text]{#x}\n", self::fromDjot("{#a%b} text{#x}\n"));
    }

    public function testQuotedBraceInRefusedAttributeRunKeepsItsQuotePair(): void
    {
        $this->assertSame("\\{k=“}” \\#a%b} [text]{#x}\n", self::fromDjot("{k=\"}\" #a%b} text{#x}\n"));
        $this->assertSame("\\{key=“}” \\#a%b}\n", self::fromDjot("{key=\"}\" #a%b}\n"));
        $this->assertSame("{\\#a%b x=”\n", self::fromDjot("{#a%b x=\"}\n"));
    }

    public function testSymbolOnlyHeadingStartsAtSAndKeepsItsCounter(): void
    {
        $this->assertSame("= **\n\n[x](#s)\n", self::fromDjot("# **\n\n[x][**]\n"));
        $this->assertSame(
            "= **\n\n= !!\n\n[x](#s)\n[y](#s-2)\n",
            self::fromDjot("# **\n\n# !!\n\n[x][**]\n[y][!!]\n"),
        );
        $this->assertSame("{#s}\n= X\n\n= **\n\n[x](#s-2)\n", self::fromDjot("{#s}\n# X\n\n# **\n\n[x][**]\n"));
    }

    public function testNoteHeadingDoesNotShadowBodyReference(): void
    {
        $this->assertSame(
            "[^1]: {#x-y}\n  = `x-y`\n\n[^1] [t][`x-y`]\n",
            self::fromDjot("[^1]: # `x-y`\n\n[^1] [t][`x-y`]\n"),
        );
    }

    public function testEscapedCollapsedKeyHasOnlyItsStructureLoss(): void
    {
        $result = Carve::importDocument("[a\\'b]: /u\n\n[a\\'b][]\n", ...Opts::import(['from' => 'djot']));

        $this->assertSame("[a\\'b][]\n", $result->source);
        $this->assertSame(['structure-unspellable'], $result->codes());
    }

    private static function fromDjot(string $source): string
    {
        return Carve::importDocument($source, ...Opts::import(['from' => 'djot']))->source;
    }
}
