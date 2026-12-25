<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Spoiler;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-023, C2-X-049: an extension source that does not read back is written as its fallback, whatever else the document
 * holds, and one that does stays (carve#8645).
 */
final class UnreadSources8645Test extends TestCase
{
    /**
     * @var string
     */
    private const CODE = '{"type":"code","value":"c"}';

    /**
     * @return iterable<string, array{list<string>, string, list<string>}> The paragraphs, the source and the losses.
     */
    public static function documents(): iterable
    {
        yield 'a core extension with the content of the unread one' => [
            [
                self::wiki('`a') . ',' . self::CODE,
                '{"type":"inline_extension","name":"wiki","children":[{"type":"text","value":"`a"}]}',
            ],
            "f`c`\n\n:wiki[`a]\n",
            ['/children/0/children/0'],
        ];

        yield 'one replaced source gives back the next' => [
            [self::wiki('`a', '!') . ',' . self::wiki('d') . ',' . self::CODE, self::wiki('`a', '!')],
            "!:wiki[d]`c`\n\n:wiki[`a]\n",
            ['/children/0/children/0'],
        ];

        $lines = implode(',{"type":"soft_break"},', array_fill(0, 9, self::wiki('`a') . ',' . self::CODE));
        $lost = array_map(static fn (int $line): string => '/children/0/children/' . 3 * $line, range(0, 8));
        $text = str_repeat('word ', 840) . 'end';

        yield 'nine lines beside a long paragraph' => [
            [$lines, '{"type":"text","value":"' . $text . '"}'],
            str_repeat("f`c`\n", 9) . "\n$text\n",
            $lost,
        ];

        yield 'nine lines in a long paragraph' => [
            [$lines . ',{"type":"soft_break"},{"type":"text","value":"' . $text . '"}'],
            str_repeat("f`c`\n", 9) . "$text\n",
            $lost,
        ];

        yield 'a source that reads back once the line above it is settled' => [
            [self::wiki('`a') . ',' . self::CODE . ',{"type":"soft_break"},' . self::wiki('d') . ',' . self::CODE],
            "f`c`\n:wiki[d]`c`\n",
            ['/children/0/children/0'],
        ];
    }

    public function testASourceThatReadsBackWithALinkDefinitionBesideAnUnreadOne(): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","children":[{"type":"paragraph","children":[' . self::wiki('`a')
                . ',{"type":"soft_break"},' . self::wiki('[link]') . ',' . self::CODE . ']},'
                . '{"type":"link_reference_definition","namespace":"link","key":"link","href":"u"}],'
                . '"extensions":[{"name":"x.wiki","version":"1","required":false,"slots":[]}]}',
        ));

        self::assertSame("f\n:wiki[[link]]`c`\n\n[link]: u\n", $written->source);
        self::assertSame(['structure-unspellable /children/0/children/0'], self::losses($written->diagnostics));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function cells(): iterable
    {
        yield 'a cell that is repaired' => ["| \\*x* * :spoiler[a\\|b] |\n"];
        yield 'a language' => ["| :spoiler[a\\|b]{:de} |\n"];
        yield 'a pipe in an attribute' => ["| :spoiler[a\\|b]{k=\"p\\|q\"} |\n"];
    }

    #[DataProvider('cells')]
    public function testASourceWithAPipeInACellStays(string $source): void
    {
        $options = new Options(extensions: [Spoiler::bundle()]);
        $written = Carve::writeWithDiagnostics(Carve::parse($source, $options), $options);

        self::assertSame($source, $written->source);
        self::assertSame([], $written->diagnostics);
    }

    /**
     * @param list<string> $paragraphs
     * @param string $source
     * @param list<string> $lost
     */
    #[DataProvider('documents')]
    public function testDocument(array $paragraphs, string $source, array $lost): void
    {
        $children = array_map(static fn (string $content): string => '{"type":"paragraph","children":[' . $content . ']}', $paragraphs);
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","children":[' . implode(',', $children) . '],'
                . '"extensions":[{"name":"x.wiki","version":"1","required":false,"slots":[]}]}',
        ));

        self::assertSame($source, $written->source);
        self::assertSame(
            array_map(static fn (string $path): string => 'structure-unspellable ' . $path, $lost),
            self::losses($written->diagnostics),
        );
    }

    public function testCommentWithAPipeInTheSourceOfARegisteredExtensionInACell(): void
    {
        $options = new Options(extensions: [Spoiler::bundle()]);
        $cell = '/children/0/children/0/children/0/children/0/children/0/children/0';

        $kept = Carve::writeWithDiagnostics(self::inCell(':spoiler[a|b]', $options), $options);
        self::assertSame("| :spoiler[a\\|b] |\n", $kept->source);
        self::assertSame([], $kept->diagnostics);

        $lost = Carve::writeWithDiagnostics(self::inCell(':spoiler[{% a|b %}]', $options), $options);
        self::assertSame("| {% a\\|b %} |\n", $lost->source);
        self::assertContains('structure-unspellable ' . $cell, self::losses($lost->diagnostics));
    }

    private static function inCell(string $source, Options $options): Document
    {
        $tree = Carve::encodeTree(Carve::parse($source, $options, false));

        return Carve::decodeTree((string)preg_replace(
            '/\{"children":(\[.*\]),"type":"paragraph"\}/',
            '{"type":"table","columns":[{"type":"table_column"}],"children":[{"type":"table_body","children":[{"type":"table_row",'
                . '"children":[{"type":"table_cell","header":false,"children":[{"type":"cell_paragraph","children":$1}]}]}]}]}',
            $tree,
        ), $options);
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return list<string>
     */
    private static function losses(array $diagnostics): array
    {
        return array_values(array_map(static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path, $diagnostics));
    }

    private static function wiki(string $body, string $fallback = 'f'): string
    {
        return '{"type":"inline_extension","name":"x.wiki","version":"1","children":[],"fallback":[{"type":"text","value":"'
            . $fallback . '"}],"source":{"form":"inline","name":"wiki","body":"' . $body . '"}}';
    }
}
