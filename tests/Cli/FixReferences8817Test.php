<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Fixer;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8817, carve#8818 and carve-js#6915; the sources equal those of `fix-references-8817.test.ts` in carve-js.
 */
final class FixReferences8817Test extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function kept(): array
    {
        return [
            'the definition stays in use' => ["See [**N**].\n\nSee [x][**N**].\n\n[**N**]: /u\n"],
            'an image uses the label too' => ["See [~~N~~].\n\nSee ![~~N~~][].\n\n[~~N~~]: /u\n"],
            'the definition comes first' => ["[**N**]: /u\n\nSee [x][**N**].\n\nSee [**N**][].\n"],
            'another definition would take it over' => ["[**N**]\n\n[**N**]: /u\n[*N*]: /v\n\n[x][*N*]\n"],
            'a label inside a kept label' => ["[x [**N**]][**M**]\n\n[**M**] [**N**]\n\n[**M**]: /m\n[**N**]: /n\n"],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nested(): array
    {
        return [
            'a reference' => ["[[a][x]][N]\n\n[x]: /x\n"],
            'an inline link' => ["[[a](/x)][N]\n"],
            'a cross-reference' => ["[see </#X> b][N]\n\n# X\n"],
            'an autolink' => ["[see <https://e.org> b][N]\n"],
        ];
    }

    #[DataProvider('nested')]
    public function testOnlyTheHeadingStaysWhereALinkWouldComeToStandInAnotherOne(string $text): void
    {
        self::assertSame("# N ##\n\n{~old~}\n\n" . $text, Fixer::fix("# N ##\n\n~~old~~\n\n" . $text, []));
    }

    public function testOnlyTheHeadingStaysThatALinkNamesByItsId(): void
    {
        self::assertSame(
            "# a_N_b\n\n{~old~}\n\n[t](#a-N-b)\n",
            Fixer::fix("# a_N_b\n\n~~old~~\n\n[t](#a-N-b)\n", ['rules' => ['djot-intraword-underscore' => 'on']]),
        );
    }

    #[DataProvider('kept')]
    public function testAReferenceThatResolvesBeforeTheFixResolvesAfterIt(string $source): void
    {
        $counts = [];
        self::assertSame($source, Fixer::fix($source, [], $counts));
        self::assertSame([], $counts);
        self::assertNotSame([], Carve::lint($source));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function fixed(): array
    {
        return [
            'between the label and the definition' => ["[**N**] and ~~old~~.\n\n[**N**]: /u\n", "[**N**] and {~old~}.\n\n[**N**]: /u\n"],
            'of the same rule' => ["[**N**] and **old**.\n\n[**N**]: /u\n", "[**N**] and *old*.\n\n[**N**]: /u\n"],
            'in the text of the reference' => [
                "[**x**][**N**]\n\n[**N**]\n\n[**N**]: /u\n",
                "[*x*][**N**]\n\n[**N**]\n\n[**N**]: /u\n",
            ],
            'in the text of a footnote' => [
                "[^**f**] [**N**]\n\n[**N**]: /u\n\n[^**f**]: **foot**\n",
                "[^**f**] [**N**]\n\n[**N**]: /u\n\n[^**f**]: *foot*\n",
            ],
            'of a heading that no longer has the label' => ["[**N**]: /u\n\n# **N**\n\n[**N**]\n", "[**N**]: /u\n\n# *N*\n\n[**N**]\n"],
            'beside the only edit that ends an abbreviation' => [
                "*[HTML]: Hy\n\n~~one~~\n\n~~a~~HTML~~s~~.\n\n**two**\n",
                "*[HTML]: Hy\n\n{~one~}\n\n~~a~~HTML~~s~~.\n\n*two*\n",
            ],
            'behind the link that holds an abbreviation' => [
                "*[HTML]: H\n\n~~one~~\n\n[HTML](/u)**b** x\n",
                "*[HTML]: H\n\n{~one~}\n\n[HTML](/u)**b** x\n",
            ],
            'of a heading that would take a label over that stays' => [
                "[**N**] [**N**][]\n\n[**N**]: /u\n\n# **N**\n",
                "[**N**] [**N**][]\n\n[**N**]: /u\n\n# *N*\n",
            ],
            'beside a heading that would take a label over' => [
                "# a ##\n\n~~x~~ **b**\n\n# a\n\nSee [a][].\n",
                "# a ##\n\n{~x~} *b*\n\n# a\n\nSee [a][].\n",
            ],
            'beside text that would come to be a link around another one' => [
                "# N a\n\n[**N** [a](/x)][]\n\n**b**\n",
                "# N a\n\n[**N** [a](/x)][]\n\n*b*\n",
            ],
            'of a heading that a link names in the text of a dead one' => [
                "# Q ##\n\n# N ##\n\n[see </#Q>][N]\n",
                "# Q\n\n# N ##\n\n[see </#Q>][N]\n",
            ],
            'of a label that changes in every place' => [
                "# **N**\n\nSee [**N**][] and [**N**][].\n",
                "# *N*\n\nSee [*N*][] and [*N*][].\n",
            ],
        ];
    }

    #[DataProvider('fixed')]
    public function testAFixOutsideAKeptLabelIsMade(string $source, string $output): void
    {
        self::assertSame($output, Fixer::fix($source, []));
        self::assertSame($output, Fixer::fix($output, []));
    }

    public function testABlockAroundAKeptLabelIsRewritten(): void
    {
        self::assertSame(
            "> a\n>\n> b [**N**] {~c~}\n\n[**N**]: /u\n",
            Fixer::fix("> a\n+\nb [**N**] ~~c~~\n\n[**N**]: /u\n", ['rules' => ['plus-attach' => 'on']]),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function included(): array
    {
        return [
            'a reference in the file' => ["# **N**\n\n{{ i.crv }}\n", "See [x][**N**].\n"],
            'a reference in the file to the second heading' => ["# **N**\n\n# *N*\n\n{{ i.crv }}\n", "See [x][*N*]\n"],
            'a reference to a heading in the file' => ["# **N**\n\n[*N*][]\n\n{{ i.crv }}\n", "# *N*\n"],
            'a definition in another included file' => ["# **N**\n\n{{ s.crv }}\n\n{{ i.crv }}\n\n# *N*\n", "See [x][**N**].\n"],
            'a definition that would take it over' => ["{{ i.crv }}\n\n[**N**][] [*N*][]\n\n[*N*]: /main\n", "# **N**\n"],
            'a link in the file that would come to stand in another one' => ["# N ##\n\n{{ i.crv }}\n", "[[a](/x)][N]\n"],
        ];
    }

    #[DataProvider('included')]
    public function testAReferenceKeepsItsTargetOverAnInclude(string $source, string $text): void
    {
        $files = ['i.crv' => $text, 's.crv' => "[**N**]: /s\n"];
        $resolver = static fn (array $request): array => ['text' => $files[$request['path']], 'id' => $request['path']];
        self::assertSame(
            $source . "\n{~old~}\n",
            Fixer::fix($source . "\n~~old~~\n", ['includes' => ['resolver' => $resolver, 'file' => 'main.crv']]),
        );
    }

    public function testTheBulletsOfAListStayAlike(): void
    {
        self::assertSame(
            "- one\n- see [**N**]\n\n[**N**]: /u\n",
            Fixer::fix("+ one\n+ see [**N**]\n\n[**N**]: /u\n", ['rules' => ['djot-plus-bullet' => 'on']]),
        );
    }

    public function testAFixRightBehindAReferenceIsLeftOut(): void
    {
        self::assertSame(
            "[y]:kbd[b]\n\n[c]{kbd}\n\n[y]: /u\n",
            Fixer::fix("[y]:kbd[b]\n\n:kbd[c]\n\n[y]: /u\n", ['upgrade' => true]),
        );
    }

    public function testAnEditThatLeavesItsOwnFindingIsLeftOut(): void
    {
        self::assertSame("~{~\n", Fixer::fix("~{~\n", ['upgrade' => true]));
    }

    public function testManyFixesBehindALabelTakeFewRuns(): void
    {
        $source = self::keys(1000);
        self::assertSame(str_replace(':kbd[b]', '[b]{kbd}', $source), Fixer::fix($source, ['upgrade' => true]));

        $small = self::keys(125);
        $excess = Linearity::excess(
            static fn () => Fixer::fix($small, ['upgrade' => true]),
            static fn () => Fixer::fix($source, ['upgrade' => true]),
            8,
            1,
        );
        self::assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    public function testAQuadraticFixFails(): void
    {
        $fix = static fn (int $count): string => Fixer::fix(self::keys($count), ['upgrade' => true]);

        self::assertGreaterThan(Linearity::LIMIT, Linearity::quadraticExcess($fix, 16, 12));
    }

    private static function keys(int $count): string
    {
        return "See [**N**].\n\n" . str_repeat("New :kbd[b] two.\n\n", $count) . "[**N**]: /u\n";
    }
}
