<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class WriterExtensionContextTest extends TestCase
{
    public function testSpoilerWithResolvedShortcut7576(): void
    {
        $options = Opts::of(['extensions' => ['carve.spoiler']]);
        $result = Carve::formatWithDiagnostics(":spoiler[[k]]\n\n[k]: u", $options);
        self::assertSame([], $result->codes());
        self::assertSame(":spoiler[[k]]\n\n[k]: u\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source, $options));
    }

    public function testDefinitionInDetails7579(): void
    {
        $options = Opts::of(['extensions' => ['carve.details']]);
        $result = Carve::formatWithDiagnostics(":::details\n[k]: u\n:::", $options);
        self::assertSame([], $result->codes());
        self::assertSame("::: details\n[k]: u\n:::\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source, $options));
    }

    public function testBareDashesInDetails7579(): void
    {
        $options = Opts::of(['extensions' => ['carve.details']]);
        $result = Carve::formatWithDiagnostics(":::details\n---", $options);
        self::assertSame(['unclosed-container-fence'], $result->codes());
        self::assertSame("::: details\n---\n:::\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source, $options));
    }

    public function testTypedDashesInDetails7579(): void
    {
        $options = Opts::of(['extensions' => ['carve.details']]);
        $result = Carve::formatWithDiagnostics(":::details\n---a", $options);
        self::assertSame(['unclosed-container-fence'], $result->codes());
        self::assertSame("::: details\n---a\n:::\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source, $options));
    }

    public function testClaimedFenceCaption7589(): void
    {
        $options = Opts::of(['extensions' => ['carve.imgFence.img']]);
        $result = Carve::formatWithDiagnostics("```img\n```\n^ **a**", $options);
        self::assertSame([], $result->codes());
        self::assertSame("```img\n```\n^ \\*\\*a**\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source, $options));
    }

    public function testNestedLiteralLabelKeepsItsDefinition7576(): void
    {
        $options = Opts::of(['extensions' => ['carve.details', 'carve.spoiler']]);
        $source = "::: details\n:spoiler[foo \\[k\\] bar]\n:::\n\n[k]: u\n";
        self::assertSame($source, Carve::format($source, $options));
    }

    public function testEscapedBracketsInClaimedFence7576(): void
    {
        $options = Opts::of(['extensions' => ['carve.imgFence.img']]);
        $source = "```img\n" . str_repeat('\\[', 8000) . "\n```\n\n[k]: u\n";
        self::assertSame($source, Carve::format($source, $options));
    }
}
