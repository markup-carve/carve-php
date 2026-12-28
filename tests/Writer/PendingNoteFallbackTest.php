<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-125 case eight, C2-W-088: a text `^[` that keeps a caret pair ordinary stays bare in every candidate, and each
 * `]` that would close it takes the backslash. A candidate then reads back, so no block keeps its authored form: the
 * line comment gets its canonical space (C2-W-059).
 */
final class PendingNoteFallbackTest extends TestCase
{
    #[DataProvider('sources')]
    public function testTheCandidateReadsBack(string $source, string $expected): void
    {
        $written = Carve::formatWithDiagnostics($source);

        $this->assertSame($expected, $written->source);
        $this->assertSame([], $written->diagnostics);
        $this->assertSame($expected, Carve::format($expected));
        $this->assertTrue(TreeEquality::equal(self::tree($source), self::tree($expected)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sources(): iterable
    {
        yield 'two notes, a closer behind the pair and a last hard break' => [
            "^[ %%c] d\n ^[a\\][\\]\\]`]`[^][]\\][b](u)[^][]\\ \r\n",
            "^[ %% c] d\n^[a\\][]\\]`]`[^][]\\][b](u)[^][]\\\n",
        ];

        yield 'closer behind the pair' => ["^[ %%c\n\\][^][]\\]\n", "^[ %% c\n\\][^][]\\]\n"];
        yield 'closer between two pairs' => ["^[ %%c\n\\][^][]\\][^][]\n", "^[ %% c\n\\][^][]\\][^][]\n"];
        yield 'closer before a link' => ["^[ %%c\n\\][^][]\\][^a](u)\n", "^[ %% c\n\\][^][]\\][^a](u)\n"];
        yield 'closer before a strong' => ["^[ %%c\n\\][^][]\\]*b*[^][]\n", "^[ %% c\n\\][^][]\\]*b*[^][]\n"];
        yield 'closer before a code span' => ["^[ %%c\n\\][^][]\\]`c`[^][]\n", "^[ %% c\n\\][^][]\\]`c`[^][]\n"];
        yield 'closer with an open bracket' => ["^[ %%c] d\n^[\\][^][][x\\]\\]\n", "^[ %% c] d\n^[\\][^][][x]\\]\n"];
        yield 'braced comment' => [
            "\\^[ {%c%}\n^[a\\][\\]\\]`]`[^][]\\][b](u)[^][]\n",
            "^[ {% c %}\n^[a\\][]\\]`]`[^][]\\][b](u)[^][]\n",
        ];

        yield 'no comment' => [
            "^[ \n^[a\\][\\]\\]`]`[^][]\\][b](u)[^][]\n",
            "^[\n^[a\\][]\\]`]`[^][]\\][b](u)[^][]\n",
        ];

        yield 'no pair to keep' => ["^[ %%c] d\n^[a\\][b](u)\n", "^\\[ %% c] d\n^\\[a][b](u)\n"];
    }

    public function testACloserInFrontOfAnUnclosedCaretBracketIsEscaped(): void
    {
        $formatted = Carve::format("^[ %%c\n^[a\\][^][]\n[^n]\\][^\n");
        $this->assertSame("^[ %% c\n^[a\\][^][]\n[^n]\\][^\n", $formatted);
        $this->assertSame($formatted, Carve::format($formatted));
    }

    /**
     * The repair rounds decide a closer whose bracket the scan does not know, so nothing extra is escaped.
     */
    #[DataProvider('ambiguousClosers')]
    public function testAnAmbiguousCloserIsLeftToTheRounds(string $source): void
    {
        $this->assertSame($source, Carve::write(Carve::parse($source)));
        $this->assertSame($source, Carve::format($source));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ambiguousClosers(): iterable
    {
        yield 'a caret bracket of text behind the closer' => ["^[a\\][^][]\\][^][]\n"];
        yield 'a bracket in the key of a footnote reference' => ["^[a\\][^][][^[n]\\]]\n"];
        yield 'three pairs' => ["^[a\\][^][]\\][^][]\\][^][]\n"];
    }

    /**
     * @return array<string, mixed>
     */
    private static function tree(string $source): array
    {
        return json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);
    }
}
