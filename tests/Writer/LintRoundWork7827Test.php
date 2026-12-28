<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Lint\Linter;
use MarkupCarve\Carve\Writer\Check\TextRequests;
use MarkupCarve\Carve\Writer\CompareSession;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7827: the lint round (C2-W-146) reads and passes nothing where no text asks for an escape.
 */
final class LintRoundWork7827Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function settled(): array
    {
        $table = "|= Rule |= Form |\n\n| a | `<b>` |\n";
        $spans = "= Title\n\nText `a{.b}` and [x]{.c}.\n\n$table";
        $escape = "Use \\*star* here.\n\n$table";

        return [
            'code spans and attributes' => [$spans, $spans],
            'an escape the first write checked' => [$escape, $escape],
            'another spelling' => ["= Title\n\n\n- `a{.b}`\n- [x]{.c}\n", "= Title\n\n- `a{.b}`\n- [x]{.c}\n"],
        ];
    }

    #[DataProvider('settled')]
    public function testReadsNoSourceAgainWhereNoTextAsks(string $source, string $expected): void
    {
        $session = new WriteSession(new TextWriteContext());

        self::assertSame($expected, $session->format($source));
        self::assertSame(0, $session->compare->positionedReads);
    }

    public function testPassesOnlyTheGroupThatAsks(): void
    {
        $plain = '';
        for ($i = 0; $i < 60; $i++) {
            $plain .= "See [a$i](/b){.c} and `*d`.\n\n";
        }
        $session = new WriteSession(new TextWriteContext());

        self::assertSame($plain . "\\~~~yaml\n", $session->format($plain . "~~~yaml\n"));
        self::assertLessThan(5, $session->groupPassesRun);
    }

    public function testKeepsEqualGroupsWhoseLayoutHasNoPlaceForThem(): void
    {
        $source = str_repeat("a \\*b\n\n", 3) . "c\n";
        $written = (new WriteSession(new TextWriteContext()))->writeWithDiagnostics(Carve::parse($source), new Layout([]));

        self::assertSame($source, $written->source);
        self::assertSame([], $written->diagnostics);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function requests(): array
    {
        return array_map(static fn (string $source): array => [$source . "\n"], [
            'a tag' => 'x <b>y</b>',
            'a tag after an abbreviation opener' => "x <HTML> y\n\n*[HTML]: z",
            'a strong opener' => 'a *b',
            'an emphasis opener' => 'a /b c',
            'a closer before braces' => '/a *b/{.c}',
            'a braced span before a closer' => "*{*f*}\nword*{.a}",
            'an attribute line' => "a\n{.b c",
            'braces before a tag node' => "a\n{#b c",
            'a table line' => '| a \\| b',
            'a table line with a break' => "| a \\\nb",
            'a tag in a link target' => '[a](/u<b>)',
            'a tag in a link title' => '[a](/u "<b>")',
            'a tag in alt text' => '![<b>](/u)',
            'a tag in an attribute' => '*a*{t="<b>"}',
            'a table line in alt text' => "![a\n| q |](/u)",
            'a tag in a note label' => 'x[^a</i> b]',
            'an attribute line in a note label' => "x[^a\n{_b_} ]",
        ]);
    }

    #[DataProvider('requests')]
    public function testFindsTheBlockOfEachTextFinding(string $source): void
    {
        $source = "plain\n\n$source\nplain\n";
        $tree = (new CompareSession(new TextWriteContext()))->read($source);
        $requests = new TextRequests(new NodeRead());
        $blocks = $requests->blocks($tree, $source);
        $findings = (new Linter())->writerFindings($source, $tree);

        self::assertNotSame([], $findings);
        self::assertNotSame([], $requests->blocks($tree, null));
        self::assertArrayNotHasKey(0, $blocks);
        self::assertEquals($findings, (new Linter())->writerFindings($source, $tree, blocks: $blocks));
    }
}
