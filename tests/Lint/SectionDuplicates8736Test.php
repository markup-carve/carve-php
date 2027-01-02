<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\Spoiler;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-086: a section is linted in its whole file, and the findings in its lines are kept.
 */
final class SectionDuplicates8736Test extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function files(): iterable
    {
        yield 'a link definition' => ["[l]: /a\n\n# T\n\n[l]: /b\n\npara\n", ['duplicate-link 5 /children/0/children/1']];
        yield 'a link definition in the section alone' => [
            "# T\n\n[l]: /a\n\n[l]: /b\n\npara\n",
            ['duplicate-link 5 /children/0/children/2'],
        ];

        yield 'a link definition outside the section alone' => ["[l]: /a\n\n[l]: /b\n\n# T\n\npara\n", []];
        yield 'a snippet' => ["{\$s}: a\n\n# T\n\n{\$s}: b\n\npara\n", ['duplicate-snippet 5 /children/0/children/1']];
        yield 'an id' => ["{#r}\npara\n\n# T\n\n{#r}\npara\n", ['duplicate-id 6 /children/0/children/1']];
        yield 'a footnote' => ["[^n]: a\n\n# T\n\n[^n]: b\n\npara\n", ['duplicate-footnote-definition 5 /children/0/children/1']];
    }

    /**
     * @param string $file
     * @param list<string> $expected
     */
    #[DataProvider('files')]
    public function testFindings(string $file, array $expected): void
    {
        $includes = new Includes(static fn (): IncludeResponse => new IncludeResponse($file, 'f.crv'));
        $found = [];
        foreach (Carve::lint("{{ f.crv #T }}\n", new Options(includes: $includes)) as $entry) {
            if (str_starts_with($entry->code->value, 'duplicate-')) {
                self::assertSame('f.crv', $entry->file);
                self::assertCount(1, $entry->includedBy ?? []);
                $code = str_replace('-reference-definition', '', $entry->code->value);
                $found[] = $code . ' ' . $this->line($file, $entry) . ' ' . $entry->path;
            }
        }

        self::assertSame($expected, $found);
    }

    private function line(string $file, Diagnostic $entry): int
    {
        return substr_count($file, "\n", 0, $entry->range->startOffset ?? 0) + 1;
    }

    /**
     * @return iterable<string, array{string, list<array{string, string|null, int}>}>
     */
    public static function unclosed(): iterable
    {
        $path = '/children/0/children/0/children/1';

        yield 'behind the section' => ["> {{ f.crv #T }}\n", []];
        yield 'in the section' => ["> {{ f.crv #Bad }}\n", [['unclosed-code-fence', $path, 18]]];
        yield 'in one section of two' => [
            "- {{ f.crv #T }}\n\n> {{ f.crv #Bad }}\n",
            [['unclosed-code-fence', '/children/1/children/0/children/1', 18]],
        ];
    }

    /**
     * @param string $source
     * @param list<array{string, string|null, int}> $expected
     */
    #[DataProvider('unclosed')]
    public function testAFenceWithoutACloserCountsInItsSectionOnly(string $source, array $expected): void
    {
        $includes = new Includes(static fn (): IncludeResponse => new IncludeResponse("= T\n\npara\n\n= Bad\n\n```js\ncode", 'f.crv'));
        $found = array_map(
            static fn (Diagnostic $entry): array => [$entry->code->value, $entry->path, $entry->range->startOffset ?? -1],
            Carve::lint($source, new Options(includes: $includes)),
        );

        self::assertSame($expected, $found);
    }

    /**
     * @param string $source
     * @param list<array{string, string|null, int}> $expected
     */
    #[DataProvider('unclosed')]
    public function testRenderReportsAFenceWithoutACloserInItsSectionOnly(string $source, array $expected): void
    {
        $includes = new Includes(static fn (): IncludeResponse => new IncludeResponse("= T\n\npara\n\n= Bad\n\n```js\ncode", 'f.crv'));
        $options = new Options(includes: $includes);
        foreach ([Carve::renderWithDiagnostics($source, $options), Engine::parseWithDiagnostics($source, $options)] as $result) {
            self::assertSame($expected, array_map(
                static fn (Diagnostic $entry): array => [$entry->code->value, $entry->path, $entry->range->startOffset ?? -1],
                $result->diagnostics,
            ));
        }
    }

    public function testRenderReportsAFenceInADefinitionTheSectionAppends(): void
    {
        $text = "= T\n\npara[^n]\n\n= Bad\n\n[^n]: {#q}\n    ```js\n    code\n";
        $options = new Options(includes: new Includes(static fn (): IncludeResponse => new IncludeResponse($text, 'f.crv')));
        $source = "{{ f.crv #T }}\n";
        foreach ([Carve::renderWithDiagnostics($source, $options), Engine::parseWithDiagnostics($source, $options)] as $result) {
            self::assertSame(['/children/0/children/2/children/0'], array_column($result->diagnostics, 'path'));
        }
    }

    /**
     * @return iterable<string, array{string, string, list<array{string, string}>}>
     */
    public static function appended(): iterable
    {
        $note = "= T\n\npara\n\n= Bad\n\n[^n]: {#q}\n    = H\n\n    para\n";
        $clamps = [
            ['include-heading-clamp', '/children/0/children/0'],
            ['include-heading-clamp', '/children/0/children/2/children/0'],
        ];

        yield 'a heading beside a section' => ["{{ f.crv #T @shift:-1 }}\n", $note, $clamps];
        yield 'a heading beside selected lines' => ["{{ f.crv @lines:1-3 @shift:-1 }}\n", $note, $clamps];
        yield 'an include beside selected lines' => [
            "{{ f.crv @lines:1-1 }}\n",
            "para\n\n[^n]: {#q}\n    {{ gone }}\n",
            [['include-not-found', '/children/0/children/1/children/0']],
        ];
    }

    /**
     * C2-N-031, C2-N-048: the definitions of the file are children of the include, and the expansion reports on them.
     *
     * @param string $source
     * @param string $text
     * @param list<array{string, string}> $expected
     */
    #[DataProvider('appended')]
    public function testTheExpansionReportsOnADefinitionOutsideTheSelection(string $source, string $text, array $expected): void
    {
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse => $request->path === 'f.crv'
            ? new IncludeResponse($text, 'f.crv')
            : new IncludeResponse(failure: IncludeFailure::NotFound));
        $found = array_map(
            static fn (Diagnostic $entry): array => [$entry->code->value, $entry->path],
            Carve::lint($source, new Options(includes: $includes)),
        );

        self::assertSame($expected, $found);
    }

    /**
     * C2-N-087: the first reach in document order supplies the path.
     */
    public function testAClampedHeadingReachedTwiceTakesTheFirstPath(): void
    {
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(
            $request->path === 'f.crv' ? "= T\n\n> {{ g.crv }}\n\n{{ g.crv }}\n" : "= G\n",
            $request->path,
        ));
        $options = new Options(includes: $includes);
        $source = "{{ f.crv @shift:-1 }}\n";
        $own = '/children/0/children/0';
        $first = '/children/0/children/1/children/0/children/0';
        $second = '/children/0/children/2/children/0';

        self::assertSame([$own, $first], array_column(Carve::lint($source, $options), 'path'));
        foreach ([Carve::renderWithDiagnostics($source, $options), Engine::parseWithDiagnostics($source, $options)] as $result) {
            self::assertSame([$own, $first, $second], array_column($result->diagnostics, 'path'));
        }
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function openers(): iterable
    {
        yield 'selected lines' => ["{{ f.crv @lines:3-5 }}\n", "para\n\n```js foo bar\nx\n```\n", 12];
        yield 'selected lines behind a byte order mark' => ["{{ f.crv @lines:3-5 }}\n", "\u{FEFF}para\n\n```js foo bar\nx\n```\n", 15];
        yield 'a file with a byte order mark' => ["{{ f.crv }}\n", "\u{FEFF}```js foo bar\nx\n```\n", 9];
        yield 'a section behind a byte order mark' => ["{{ f.crv #T }}\n", "\u{FEFF}= T\n\n```js foo bar\nx\n```\n", 14];
    }

    /**
     * C2-N-020: a range inside a block counts in the file, as the position of the block does.
     */
    #[DataProvider('openers')]
    public function testARangeInsideASelectedBlockCountsInTheFile(string $source, string $text, int $start): void
    {
        $options = new Options(includes: new Includes(static fn (): IncludeResponse => new IncludeResponse($text, 'f.crv')));
        foreach ([Carve::renderWithDiagnostics($source, $options), Engine::parseWithDiagnostics($source, $options)] as $at => $result) {
            self::assertSame(['fence-title-syntax'], $result->codes());
            self::assertSame($start, $result->diagnostics[0]->range?->startOffset, "result {$at}");
        }
    }

    public function testAFindingInsideAClaimedExtensionIsKept(): void
    {
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse|IncludeFailure => $request->path === 'f.crv'
            ? new IncludeResponse("= T\n\n::: details \"D\"\n{{ gone }}\n:::\n", 'f.crv')
            : IncludeFailure::NotFound);
        $options = new Options(extensions: [Details::bundle()], includes: $includes);
        foreach (["{{ f.crv }}\n", "> {{ f.crv #T }}\n"] as $source) {
            $codes = array_map(static fn (Diagnostic $entry): string => $entry->code->value, Carve::lint($source, $options));
            self::assertSame(['include-unreadable'], $codes, $source);
        }
        $twice = Carve::lint("{{ f.crv }}\n\nx\n\n{{ f.crv }}\n", $options);
        self::assertSame(0, $twice[0]->includedBy[0]->range->startOffset ?? null);
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function claimedFences(): iterable
    {
        $block = "= A\n\npara\n\n= B\n\n::: details \"D\"\n```js\ncode\n:::\n";
        $note = "= A\n\npara\n\n= B\n\npara[^n]\n\n[^n]: {#q}\n    ::: details \"D\"\n    ```js\n    code\n    :::\n\nend\n";
        $twice = "{{ f.crv #A }}\n\n{{ f.crv #B }}\n";

        yield 'behind the first section' => [$twice, $block, 16];
        yield 'in the first section' => ["{{ f.crv #B }}\n\n{{ f.crv #A }}\n", $block, 0];
        yield 'in a note the first section appends' => [$twice, $note, 16];
        yield 'in a note that ends the section' => [
            "{{ f.crv #B }}\n\n{{ f.crv }}\n",
            str_replace("\nend\n", '', $note),
            0,
        ];

        yield 'in both' => ["{{ f.crv #B }}\n\n{{ f.crv }}\n", $block, 0];
    }

    /**
     * C2-N-086, C2-N-087: the first include whose section holds the fence supplies the sites.
     */
    #[DataProvider('claimedFences')]
    public function testAFenceInAClaimedExtensionNamesTheIncludeThatHoldsIt(string $source, string $text, int $site): void
    {
        $includes = new Includes(static fn (): IncludeResponse => new IncludeResponse($text, 'f.crv'));
        $sites = [];
        foreach (Carve::lint($source, new Options(extensions: [Details::bundle()], includes: $includes)) as $entry) {
            if ($entry->code->value === 'unclosed-code-fence') {
                $sites[] = $entry->includedBy[0]->range->startOffset ?? null;
            }
        }

        self::assertSame([$site], $sites);
    }

    /**
     * @return iterable<string, array{string, list<int>}>
     */
    public static function endingDefinitions(): iterable
    {
        $next = "= C\n\n[^m]: y[^yy]\n";

        yield 'a footnote' => ["= B\n\npara[^n]\n\n[^n]: x[^zz]\n\n{$next}", [5]];
        yield 'a footnote behind a link definition' => ["= B\n\n[para][l][^n]\n\n[l]: /u\n\n[^n]: x[^zz]\n\n{$next}", [7]];
        yield 'a footnote behind a subheading' => ["= B\n\n== S\n\n[^n]: x[^zz]\n\n{$next}", [5, 5]];
        yield 'a footnote behind a claimed fence' => ["= B\n\npara[^n]\n\n::: details\nx\n:::\n\n[^n]: x[^zz]\n\n{$next}", [9]];
        yield 'a footnote in front of the section' => ["[^n]: x[^zz]\n\n= B\n\npara[^n]\n\n{$next}", []];
        yield 'a block alone' => ["{#B}\npara[^n]\n\n[^n]: x[^zz]\n\n{$next}", []];
    }

    /**
     * C2-N-028, C2-N-086: the definitions at the end of a section are blocks of it.
     *
     * @param string $text
     * @param list<int> $lines
     */
    #[DataProvider('endingDefinitions')]
    public function testADefinitionThatEndsTheSectionIsLinted(string $text, array $lines): void
    {
        $includes = new Includes(static fn (): IncludeResponse => new IncludeResponse($text, 'f.crv'));
        $found = [];
        foreach (Carve::lint("{{ f.crv #B }}\n", new Options(includes: $includes, extensions: [Details::bundle()])) as $entry) {
            $found[] = $this->line($text, $entry);
        }

        self::assertSame($lines, $found);
    }

    /**
     * C2-N-087: the first selected visit keeps the finding, also where only a later one holds both definitions.
     */
    #[TestWith(["{{ f.crv #B }}\n\n{{ f.crv }}\n"])]
    #[TestWith(["{{ f.crv }}\n\n{{ f.crv #B }}\n"])]
    public function testARepeatedDefinitionNamesTheFirstIncludeThatHoldsIt(string $source): void
    {
        $text = "[^m]: y\n\n= B\n\npara[^m]\n\n[^m]: z\n";
        $includes = new Includes(static fn (): IncludeResponse => new IncludeResponse($text, 'f.crv'));
        $found = [];
        foreach (Carve::lint($source, new Options(includes: $includes)) as $entry) {
            if ($entry->code->value === 'duplicate-footnote-definition') {
                $found[] = [$this->line($text, $entry), $entry->includedBy[0]->range->startOffset ?? null];
            }
        }

        self::assertSame([[7, 0]], $found);
    }

    public function testARepeatedIdOfAClaimedExtensionKeepsItsPath(): void
    {
        $text = "= B\n\n{#r}\npara\n\n{#r}\n::: details \"D\"\nhello\n:::\n";
        $includes = new Includes(static fn (): IncludeResponse => new IncludeResponse($text, 'f.crv'));
        $paths = [];
        foreach (Carve::lint("{{ f.crv #B }}\n", new Options(includes: $includes, extensions: [Details::bundle()])) as $entry) {
            if ($entry->code->value === 'duplicate-id') {
                $paths[] = $entry->path;
            }
        }

        self::assertSame(['/children/0/children/2'], $paths);
    }

    public function testARepeatedDefinitionOfAnIncludeInAClaimedExtensionKeepsItsPath(): void
    {
        $text = "= B\n\npara[^n]\n\n[^n]: x\n\n[^n]: y\n";
        $includes = new Includes(static fn (): IncludeResponse => new IncludeResponse($text, 'f.crv'));
        $paths = [];
        $source = "::: details\nin\n\n{{ f.crv #B }}\n:::\n";
        foreach (Carve::lint($source, new Options(includes: $includes, extensions: [Details::bundle()])) as $entry) {
            if ($entry->code->value === 'duplicate-footnote-definition') {
                $paths[] = $entry->path;
            }
        }

        self::assertSame(['/children/0/fallback/1/children/3'], $paths);
    }

    /**
     * C2-N-086: below a claimed extension the section ends at the same line as anywhere else.
     *
     * @param string $text
     * @param string $code
     * @param list<int> $lines
     */
    #[TestWith(["= B\n\npara[^n]\n\n::: details\nx\n:::\n\n[^n]: x[^zz]\n", 'unresolved-footnote', [9]])]
    #[TestWith(["[^n]: {#r}\n    > x\n\n= B\n\n{#r}\npara[^n]\n", 'duplicate-id', [6]])]
    public function testASectionInAClaimedExtensionEndsAtTheSameLine(string $text, string $code, array $lines): void
    {
        $includes = new Includes(static fn (): IncludeResponse => new IncludeResponse($text, 'f.crv'));
        foreach (["{{ f.crv #B }}\n", "::: details\n{{ f.crv #B }}\n:::\n"] as $source) {
            $found = [];
            foreach (Carve::lint($source, new Options(includes: $includes, extensions: [Details::bundle()])) as $entry) {
                if ($entry->code->value === $code) {
                    $found[] = $this->line($text, $entry);
                }
            }

            self::assertSame($lines, $found);
        }
    }

    /**
     * C2-N-087: the fallback of an extension around the include holds the blocks of the file without their extensions.
     *
     * @param string $include
     * @param string $text
     * @param string $code
     * @param string $path
     */
    #[TestWith(['{{ f.crv }}', "= B\n\n::: details\n**b**\n:::\n", 'markdown-strong-double-star', '/children/1/children/0'])]
    #[TestWith(['{{ f.crv #B }}', "= B\n\n::: details\n**b**\n:::\n", 'markdown-strong-double-star', '/children/1/children/0'])]
    #[TestWith(['{{ f.crv @lines:3-9 }}', "a\n\n::: details\n**b**\n:::\n", 'markdown-strong-double-star', '/children/0/children/0'])]
    #[TestWith(['{{ f.crv #B }}', "{#r}\npara\n\n= B\n\n{#r}\n::: details\nx\n:::\n", 'duplicate-id', '/children/1'])]
    #[TestWith(['{{ f.crv }}', ":spoiler[{x}]\n", 'unattached-inline-attribute', '/children/0/children/0'])]
    #[TestWith(['{{ f.crv }}', ":nope[{x}]\n", 'unattached-inline-attribute', '/children/0/children/0'])]
    #[TestWith(['{{ f.crv }}', ":spoiler[:spoiler[**b**]]\n", 'markdown-strong-double-star', '/children/0/children/0/children/0'])]
    public function testAFindingInANestedClaimedExtensionHasThePathOfItsBlock(
        string $include,
        string $text,
        string $code,
        string $path,
    ): void {
        $includes = new Includes(static fn (): IncludeResponse => new IncludeResponse($text, 'f.crv'));
        $paths = [];
        $source = "::: details\n{$include}\n:::\n";
        foreach (Carve::lint($source, new Options(includes: $includes, extensions: [Details::bundle(), Spoiler::bundle()])) as $entry) {
            if ($entry->code->value === $code) {
                $paths[] = $entry->path;
            }
        }

        self::assertSame(['/children/0/fallback/0' . $path], $paths);
    }

    public function testTheSectionOfAnotherFileWithTheSameTextDoesNotCount(): void
    {
        $text = "= T\n\npara\n\n= Bad\n\n```js\ncode";
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse($text, $request->path));
        $found = Carve::lint("{{ a.crv #T }}\n\n{{ b.crv #Bad }}\n", new Options(includes: $includes));

        self::assertSame(['b.crv'], array_map(static fn (Diagnostic $entry): ?string => $entry->file, $found));
    }

    public function testTheRangeOfAFootnoteBehindAttributeLinesIsItsMarker(): void
    {
        $source = "x[^n]\n\n[^n]: a\n\n{.k}\n{.l}\n[^n]: b\n";
        $found = [
            ...Carve::lint($source),
            ...Carve::renderWithDiagnostics($source)->diagnostics,
            ...Engine::parseWithDiagnostics($source)->diagnostics,
        ];

        self::assertCount(3, $found);
        foreach ($found as $entry) {
            self::assertSame([26, 31], [$entry->range?->startOffset, $entry->range?->endOffset]);
        }
    }
}
