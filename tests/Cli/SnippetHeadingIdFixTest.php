<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Fixer;
use MarkupCarve\Carve\Cli\HeadingIdFix;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SnippetHeadingIdFixTest extends TestCase
{
    public function testPinsIdAndMovesLinksCrossrefsAndReferenceDefinitions(): void
    {
        $source = "{\$v}: 2.4\n\n= Upgrade to Orbit {{ \$v }}\n\n"
            . "[go](#Upgrade-to-Orbit-2-4) and </#Upgrade-to-Orbit-2-4>\n\n[x][target]\n\n[target]: #Upgrade-to-Orbit-2-4\n";
        $expected = "{\$v}: 2.4\n\n{#Upgrade-to-Orbit}\n= Upgrade to Orbit {{ \$v }}\n\n"
            . "[go](#Upgrade-to-Orbit) and </#Upgrade-to-Orbit>\n\n[x][target]\n\n[target]: #Upgrade-to-Orbit\n";
        $counts = [];
        self::assertSame($expected, Fixer::fix($source, [], $counts));
        self::assertSame(['snippet-in-heading-id' => 1], $counts);
        self::assertSame($expected, Fixer::fix($expected, []));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function headings(): array
    {
        return [
            'quote' => ["> = H {{ \$v }}\n", "> {#H}\n> = H {{ \$v }}\n"],
            'list' => ["- = H {{ \$v }}\n", "- {#H}\n  = H {{ \$v }}\n"],
            'hash' => ["# H {{ \$v }}\n", "{#H}\n# H {{ \$v }}\n"],
            'unicode' => ["= Größe {{ \$v }}\n", "{id=\"Größe\"}\n= Größe {{ \$v }}\n"],
            'nested' => ["- > = B {{ \$v }}\n", "- > {#B}\n  > = B {{ \$v }}\n"],
            'numbered' => ["1. x\n\n   = C {{ \$v }}\n", "1. x\n\n   {#C}\n   = C {{ \$v }}\n"],
            'task' => [": t\n\n- [ ] = D {{ \$v }}\n", ": t\n\n- [ ] {#D}\n      = D {{ \$v }}\n"],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unseenReferences(): array
    {
        return [
            'text fragment' => ["[go](#H-2-4:~:text=foo)\n"],
            'character reference' => ["```=html\n<a href='&#35;H-2-4'>x</a>\n```\n"],
            'include' => ["{{ other.crv }}\n"],
        ];
    }

    #[DataProvider('unseenReferences')]
    public function testLeavesAHeadingWhoseReferencesItCannotFollow(string $tail): void
    {
        $source = '{$v}: 2.4' . "\n\n" . '= H {{ $v }}' . "\n\n" . $tail;
        self::assertSame($source, Fixer::fix($source, []));
    }

    public function testFixesOnlyReportedHeadings(): void
    {
        $source = '{$v}: 2.4' . "\n\n%% carve-lint-disable-next-line snippet-in-heading-id\n"
            . '= A {{ $v }}' . "\n\n" . '= B {{ $v }}' . "\n";
        self::assertSame(str_replace('= B', "{#B}\n= B", $source), Fixer::fix($source, []));
    }

    public function testPreservesCrLf(): void
    {
        $source = "{\$v}: 2.4\r\n\r\n= H {{ \$v }}\r\n";
        self::assertSame("{\$v}: 2.4\r\n\r\n{#H}\r\n= H {{ \$v }}\r\n", Fixer::fix($source, []));
    }

    #[DataProvider('headings')]
    public function testAddsIdLineInContainers(string $heading, string $fixed): void
    {
        $definition = "Über {{ \$v }}\n\n{\$v}: 2.4.0\n\n";
        self::assertSame($definition . $fixed, Fixer::fix($definition . $heading, []));
    }

    public function testLeavesUnsafeChanges(): void
    {
        $definition = "{\$v}: 2.4\n\n";
        foreach (
            [
                "{#H}\n= Other\n\n= H {{ \$v }}\n",
                "= H\n\n= H {{ \$v }}\n",
                "= H {{ \$v }}\n\n= H 2.4\n",
                "= H {{ \$v }}\n\n```=html\n<a href=\"#H-2-4\">x</a>\n```\n",
                "= Größe {{ \$v }}\n\n[x](#Gr%C3%B6%C3%9Fe-2-4)\n",
                "= H {{ \$v }}\n\n```=html\n<a href=\"#H-2-4:~:text=foo\">x</a>\n```\n",
                "= H {{ \$v }}\n\n```=html\n<p id=\"H\">x</p>\n```\n",
                "= H {{ \$v }}\n\n```=html\n<p aria-labelledby=\"a H-2-4\">x</p>\n```\n",
                "= H {{ \$v }}\n\n[x#H-2-4]: #H%2D2%2D4\n",
            ] as $tail
        ) {
            self::assertSame($definition . $tail, Fixer::fix($definition . $tail, []));
        }
    }

    public function testUnknownIdModeWithholdsSingleFindingFix(): void
    {
        $source = "{\$v}: 2.4\n\n= Upgrade {{ \$v }}\n\n[x](#upgrade-2-4)\n";
        self::assertSame([], HeadingIdFix::plans($source, null));
        self::assertStringContainsString(
            "{#upgrade}\n= Upgrade {{ \$v }}\n\n[x](#upgrade)",
            Fixer::fix($source, ['headingIds' => 'lower']),
        );
    }
}
