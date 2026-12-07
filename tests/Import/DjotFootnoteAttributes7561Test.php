<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Import\HubImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7561: Djot attributes that look like footnote markup (carve-js `djot-footnote-attributes-7561.test.ts`).
 */
final class DjotFootnoteAttributes7561Test extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function marks(): array
    {
        $marks = [
            'role=doc-noteref', 'role=doc-backlink', 'role=doc-endnotes', 'role=doc-footnote', '.footnote-ref',
            '.footnoteRef', '.footnote-backref', '.footnote-back', '.footnotes', '.footnote', 'data-footnote-ref',
            'data-footnote-backref',
        ];

        return array_combine($marks, array_map(static fn (string $mark): array => [$mark], $marks));
    }

    #[DataProvider('marks')]
    public function testLinksSpansAndSuperscriptsAreKept(string $mark): void
    {
        $lines = [
            "a [x](#n){{$mark}} b", "a [1](#fn1){{$mark}} b", "[x](#n){{$mark}}", "a [x]{{$mark}} b",
            "a {^[x](#n)^}{{$mark}} b", "a {^[x](#n){{$mark}}^} b", "a {^q [x](#n) r^}{{$mark}} b",
        ];
        foreach ($lines as $line) {
            $this->assertImport("$line\n", "$line\n", $mark);
            $this->assertImport("p[^1]\n\n$line\n\n[^1]: one\n", "p[^1]\n\n$line\n\n[^1]: one\n", $mark);
        }
    }

    #[DataProvider('marks')]
    public function testLinksInNotesAreKept(string $mark): void
    {
        foreach (["one [z](#y){{$mark}}", "[z](#y){{$mark}}", "one [z](#fnref1){{$mark}} [w](#y){{$mark}}"] as $body) {
            $this->assertImport("a[^1]\n\n[^1]: $body\n", "a[^1]\n\n[^1]: $body\n", $mark);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function kept(): array
    {
        return [
            'references and notes beside such links' => ["a[^1] [x](#n){role=doc-noteref}\n\n[^1]: one [z](#y){.footnote-backref}\n"],
            'the id and target of a reference' => ["[x](#fn1){#fnref1 role=doc-noteref}\n\na[^1]\n\n[^1]: one\n"],
            'a reference with a class' => ["a[^1]{.footnote-backref} b\n\n[^1]: one\n"],
            'a reference with an id' => ["a[^1]{#x} b\n\n[^1]: one\n"],
            'a reference with both' => ["a[^1]{#x .footnotes} b\n\n[^1]: one\n"],
            'a reference in a superscript' => ["a {^[^1]^} b\n\n[^1]: one\n"],
            'a reference in a marked superscript' => ["a {^[^1]^}{.footnote-ref} b\n\n[^1]: one\n"],
            'a note that ends in a list' => ["a[^1]\n\n[^1]: one\n\n  - x\n"],
            'a note with two references' => ["a[^1] b[^1]\n\n[^1]: one\n"],
        ];
    }

    #[DataProvider('kept')]
    public function testDjotIsKept(string $input): void
    {
        $this->assertImport($input, $input);
    }

    public function testIdOfAReferenceIsReadInAnyCase(): void
    {
        $this->assertImport("a[^1]{#q} b\n\n[^1]: one\n", "a[^1]{ID=q} b\n\n[^1]: one\n");
    }

    public function testUnresolvedReferenceIsNoNoteReference(): void
    {
        $result = HubImporter::import("[x][zz]{#fnref1 href=\"#fn1\" role=doc-noteref}\n", ImportFormat::Djot);
        $this->assertSame("[x][zz]{#fnref1 role=doc-noteref}\n\n[zz]: #fn1\n", $result->source);
    }

    public function testMarkdownLinksWithSuchAttributeListsAreKept(): void
    {
        $marks = ['role=doc-noteref', 'role=doc-backlink', '.footnote-backref', 'data-footnote-ref=q', 'data-footnote-backref=q'];
        foreach (['gfm', 'markdown'] as $format) {
            foreach ($marks as $mark) {
                $text = "a [x](#n){{$mark}} b\n";
                $this->assertSame($text, HubImporter::import($text, ImportFormat::from($format), attributes: true)->source);
            }
        }
        $note = "a[^1]{.footnote-backref}\n\n[^1]: one [z](#y){.footnote-backref}\n";
        $this->assertSame($note, HubImporter::import($note, ImportFormat::Gfm, attributes: true)->source);
        // A list right above a definition attaches to the section that holds the notes.
        $above = HubImporter::import("a[^1]\n\n{.x}\n[^1]: one\n", ImportFormat::Gfm, attributes: true);
        $this->assertStringContainsString('[^1]: one', $above->source);
    }

    /**
     * A Djot attribute always has a value; Carve writes an empty one bare.
     */
    private function assertImport(string $expected, string $input, string $mark = ''): void
    {
        $source = str_starts_with($mark, 'data-') ? str_replace($mark, $mark . '=""', $input) : $input;
        $result = HubImporter::import($source, ImportFormat::Djot);
        $this->assertSame($expected, $result->source);
        $this->assertSame([], $result->diagnostics);
    }
}
