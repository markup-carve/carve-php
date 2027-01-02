<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-098: the Markdown export writes `note_N` for a note label that GFM does not read as one of its own
 * (markup-carve/carve#8894).
 */
final class MarkdownNoteLabels8894Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function documents(): array
    {
        $long = str_repeat('é', 999);

        return [
            'labels that differ in case' => ["[^a]: x\n\n[^A]: y\n", "[^a]: x\n[^note_1]: y\n"],
            'a label with a space' => ["a[^my note]\n\n[^my note]: hello\n", "a[^note_1]\n\n[^note_1]: hello\n"],
            'the note referenced first' => [
                "x[^A] y[^a]\n\n[^a]: one\n\n[^A]: two\n", "x[^A] y[^note_1]\n\n[^note_1]: one\n[^A]: two\n",
            ],
            'an unused note behind the used ones' => [
                "x[^A]\n\n[^a]: one\n\n[^b c]: two\n\n[^A]: three\n\n[^d e]: four\n",
                "x[^A]\n\n[^note_1]: one\n[^note_2]: two\n[^A]: three\n[^note_3]: four\n",
            ],
            'a reference inside a note' => [
                "x[^p q]\n\n[^a]: one\n\n[^A]: two\n\n[^p q]: see[^A]\n",
                "x[^note_1]\n\n[^note_2]: one\n[^A]: two\n[^note_1]: see[^A]\n",
            ],
            // C2-I-127: a pair of Unicode 17, which the mbstring of PHP 8.4 does not know.
            'labels that differ in the case of a new letter' => ["[^\u{A7CE}]: x\n\n[^\u{A7CF}]: y\n", "[^\u{A7CE}]: x\n[^note_1]: y\n"],
            'labels that fold to two letters' => [
                "x[^ss] y[^ß]\n\n[^ß]: one\n\n[^ss]: two\n", "x[^ss] y[^note_1]\n\n[^note_1]: one\n[^ss]: two\n",
            ],
            'a series that is taken' => [
                "x[^a b] y[^Note_1] z[^note2_2-2] n^[inline]\n\n[^a b]: 1\n\n[^Note_1]: 2\n\n[^note2_2-2]: 3\n",
                "x[^note3_1] y[^Note_1] z[^note2_2-2] n[^1]\n\n[^1]: inline\n[^note3_1]: 1\n[^Note_1]: 2\n[^note2_2-2]: 3\n",
            ],
            'a label GFM reads' => ["A[^*a|_é_]\n\n[^*a|_é_]: Hi\n", "A[^*a|_é_]\n\n[^*a|_é_]: Hi\n"],
            'a label of 999 code points' => ["A[^{$long}]\n\n[^{$long}]: Hi\n", "A[^{$long}]\n\n[^{$long}]: Hi\n"],
            'a label of 1000 code points' => ["A[^{$long}a]\n\n[^{$long}a]: Hi\n", "A[^note_1]\n\n[^note_1]: Hi\n"],
            'a reference without a note' => [
                "A[^a b] B[^note_1] C[^c d]\n\n[^c d]: x\n",
                "A\\[^a b\\] B\\[^note_1\\] C[^note_1]\n\n[^note_1]: x\n",
            ],
            'the notes of an included file' => [
                "a[^m n]\n\n[^m n]: A\n\n{{ b }}\n", "a[^note_1]\n\nb[^note_2]\n\n[^note_1]: A\n[^note_2]: B\n",
            ],
        ];
    }

    #[DataProvider('documents')]
    public function testMarkdownLabels(string $source, string $expected): void
    {
        $result = (new MarkdownExporter())->export(Carve::parse($source, self::options()), new Options(strictLosses: true));
        $this->assertSame($expected, $result->output);
    }

    /**
     * A generated label makes a link text more likely to read as the label of a note (markup-carve/carve#8889).
     */
    #[DataProvider('links')]
    public function testLinkTextThatReadsAsALabelKeepsItsDestination(string $source, string $expected): void
    {
        $this->assertSame($expected, Carve::writeTo('markdown', Carve::parse($source)));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function links(): array
    {
        return [
            'inline' => ["[\\^note_1](/u) x[^a b]\n\n[^a b]: hi\n", "[\\^note_1](/u) x[^note_1]\n\n[^note_1]: hi\n"],
            'reference' => ["[\\^A][r] x[^a]\n\n[^a]: hi\n\n[r]: /u \"t\"\n", "[\\^A](/u \"t\") x[^a]\n\n[^a]: hi\n"],
            'cross-reference' => ["= \\^a\n\n</#a> x[^a]\n\n[^a]: hi\n", "# ^a\n\n[\\^a](#a) x[^a]\n\n[^a]: hi\n"],
            'bidi control' => ["[\u{202A}\\^a](/u) x[^a]\n\n[^a]: hi\n", "[\\^a](/u) x[^a]\n\n[^a]: hi\n"],
            'text with a space' => ["[\\^a b](/u) x[^a]\n\n[^a]: hi\n", "[^a b](/u) x[^a]\n\n[^a]: hi\n"],
        ];
    }

    #[DataProvider('unreadable')]
    public function testLabelThatGfmDoesNotRead(string $label): void
    {
        $result = (new MarkdownExporter())->export(Carve::parse("A[^{$label}]\n\n[^{$label}]: Hi\n"), new Options());
        $this->assertSame("A[^note_1]\n\n[^note_1]: Hi\n", $result->output);
    }

    /**
     * @return array<array{string}>
     */
    public static function unreadable(): array
    {
        return [['a\\]b'], ['a&b'], ['a`b'], ['<'], ['a>'], ["\u{202A}"], ["a\u{2069}"], ["a\u{85}"], ["a\u{7F}"]];
    }

    public function testPlainTextKeepsTheKey(): void
    {
        $result = Carve::writeTo('plain', Carve::parse("a[^my note]\n\n[^my note]: hello\n"));
        $this->assertSame("a[my note]\n\n[^my note]: hello\n", $result);
    }

    private static function options(): Options
    {
        return new Options(includes: new Includes(
            static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(text: "b[^m n]\n\n[^m n]: B\n", id: $request->path),
        ));
    }
}
