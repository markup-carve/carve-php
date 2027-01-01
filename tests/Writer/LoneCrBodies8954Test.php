<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-057, C2-W-016: the line ending takes a lone CR, so an item, a description or a term that holds nothing else is
 * empty (carve#8954).
 */
final class LoneCrBodies8954Test extends TestCase
{
    /**
     * @var string
     */
    private const A = '{"type":"paragraph","children":[{"type":"text","value":"a"}]}';

    /**
     * @var string
     */
    private const CR = '{"type":"text","value":"\r"}';

    /**
     * @var string
     */
    private const SOFT = '{"type":"soft_break"}';

    /**
     * @return iterable<string, array{string, list<string>}> The content, and what it reports below the body.
     */
    public static function contents(): iterable
    {
        yield 'a CR' => [self::paragraph(self::CR), ['/0/0']];
        yield 'a CR between blanks' => [self::paragraph('{"type":"text","value":" \r "}'), ['/0/0']];
        yield 'a CR and an empty text' => [self::paragraph(self::CR, '{"type":"text","value":""}'), ['/0/0']];
        yield 'a CR and a soft break' => [self::paragraph(self::CR, self::SOFT), ['/0/0', '/0/1']];
        yield 'a soft break and a CR' => [self::paragraph(self::SOFT, self::CR), ['/0/0', '/0/1']];
        yield 'a CR on each line' => [self::paragraph(self::CR, self::SOFT, self::CR), ['/0/0', '/0/1', '/0/2']];
        yield 'two paragraphs' => [self::paragraph(self::CR) . ',' . self::paragraph(self::CR), ['/0/0', '/1/0']];
        yield 'small caps' => [self::paragraph(self::block('small_caps', self::CR)), ['/0/0', '/0/0/0']];
        yield 'a section' => [self::block('section', self::paragraph(self::CR)), ['/0', '/0/0/0']];
        yield 'a heading' => ['{"type":"heading","level":1,"children":[' . self::CR . ']}', ['/0']];
        yield 'a paragraph with attributes' => [
            '{"type":"paragraph","attrs":{"id":"x"},"children":[' . self::CR . ']}',
            ['/0'],
        ];
    }

    /**
     * @param string $content
     * @param list<string> $held
     */
    #[DataProvider('contents')]
    public function testWritesACommentInAnItemAndADescription(string $content, array $held): void
    {
        $at = static fn (string $path): array => [$path, ...array_map(static fn (string $below): string => $path . $below, $held)];
        $this->assertWritten("- %%\n- a\n", $at('/0/0'), self::list($content, self::A));
        $this->assertWritten("- a\n- %%\n", $at('/0/1'), self::list(self::A, $content));
        $this->assertWritten("- a\n- %%\n- a\n", $at('/0/1'), self::list(self::A, $content, self::A));
        $ordered = str_replace(
            '{"kind":"bullet","char":"-"}',
            '{"kind":"ordered","style":"1","delimiter":")","start":2}',
            self::list($content, self::A),
        );
        $this->assertWritten("2) %%\n3) a\n", $at('/0/0'), $ordered);
        $this->assertWritten("> - %%\n> - a\n", $at('/0/0/0'), self::block('block_quote', self::list($content, self::A)));
        $nested = self::list(self::A . ',' . self::list($content, self::A), self::A);
        $this->assertWritten("- a\n  - %%\n  - a\n- a\n", $at('/0/0/1/0'), $nested);
        $this->assertWritten(":: t\n: %%\n:: u\n: a\n", $at('/0/1'), self::block('definition_list', implode(',', [
            self::term('t'), self::block('definition_description', $content),
            self::term('u'), self::block('definition_description', self::A),
        ])));
    }

    public function testWritesACommentInATerm(): void
    {
        $entries = self::block('definition_term', self::CR) . ',' . self::block('definition_description', self::A);
        $this->assertWritten(":: %%\n: a\n", ['/0/0'], self::block('definition_list', $entries));
    }

    public function testKeepsTheTaskOfTheItem(): void
    {
        $task = str_replace(
            '{"type":"list_item",',
            '{"type":"list_item","task":{"mark":"x"},',
            self::list(self::paragraph(self::CR)),
        );
        $this->assertWritten("- [x] %%\n", ['/0/0', '/0/0/0/0'], $task);
    }

    /**
     * C2-W-117: the first content takes the place behind the marker.
     */
    public function testLeavesOutTheLinesOfACrInFrontOfTheContent(): void
    {
        $this->assertWritten("- a\n- a\n", ['/0/0/0', '/0/0/0/0'], self::list(self::paragraph(self::CR) . ',' . self::A, self::A));
        $x = '{"type":"text","value":"x"}';
        $this->assertWritten("- x\n- a\n", ['/0/0/0/0/value', '/0/0/0/1'], self::list(self::paragraph(self::CR, self::SOFT, $x), self::A));
        $caps = self::block('small_caps', self::CR . ',' . self::SOFT . ',' . $x);
        $this->assertWritten("- x\n- a\n", ['/0/0/0/0', '/0/0/0/0/0/value'], self::list(self::paragraph($caps), self::A));
        $feed = '{"type":"text","value":"\r\nx"}';
        $this->assertWritten("- x\n- a\n", ['/0/0/0/0/value'], self::list(self::paragraph($feed), self::A));
    }

    public function testKeepsTheAttributesOfAParagraphBehindACr(): void
    {
        foreach (['{"type":"text","value":"\r\nb"}', '{"type":"text","value":"\r"},{"type":"text","value":"\nb"}'] as $content) {
            $written = Carve::writeWithDiagnostics(Carve::decodeTree('{"type":"document","astVersion":"3.0","children":['
                . self::list('{"type":"paragraph","attrs":{"id":"x"},"children":[' . $content . ']}') . ']}'));
            self::assertSame("- {#x}\n  b\n", $written->source);
            self::assertStringContainsString('id="x"', Carve::render($written->source));
            self::assertNotContains(
                '/children/0/children/0/children/0/attrs',
                array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $written->diagnostics),
            );
        }
    }

    /**
     * The line ending takes one CR only, so a second one on the line is content.
     */
    public function testKeepsALineOfTwoCrs(): void
    {
        $two = '{"type":"text","value":"\r\r"}';
        $x = '{"type":"text","value":"x"}';
        $this->assertWritten("- \r\r\n- a\n", ['/0/0/0/0/value'], self::list(self::paragraph($two), self::A), false);
        $this->assertWritten("- \r\r\n- a\n", ['/0/0/0/1/value'], self::list(self::paragraph(self::CR, self::CR), self::A), false);
        $this->assertWritten("- \r\r\n  x\n- a\n", ['/0/0/0/0/value'], self::list(self::paragraph($two, self::SOFT, $x), self::A), false);
        $split = self::paragraph(self::SOFT, self::CR, self::CR, self::SOFT, $x);
        $this->assertWritten("- \r\r\n  x\n- a\n", ['/0/0/0/0', '/0/0/0/2/value'], self::list($split, self::A), false);
        $this->assertWritten("- \rx\n- a\n", [], self::list(self::paragraph(self::CR, $x), self::A), false);
    }

    /**
     * A CR behind the last line break of a text stands on the line of the text behind it.
     */
    public function testKeepsTheCrBehindALineBreakOfAnotherText(): void
    {
        $lead = '{"type":"text","value":"\n\r"}';
        $behind = '{"type":"text","value":"\r\nx"}';
        $lost = ['/0/0/0/0/value', '/0/0/0/1/value'];
        $this->assertWritten("- \r\r\n  x\n- a\n", $lost, self::list(self::paragraph($lead, $behind), self::A), false);
        $heading = '{"type":"heading","level":2,"children":[' . $lead . ',' . $behind . ']}';
        $this->assertWritten("- == \r\r\n     x\n", $lost, self::list($heading), false);
        $caps = self::block('small_caps', self::SOFT . ',' . self::CR);
        $this->assertWritten("- \r\r\n  x\n", ['/0/0/0/0', '/0/0/0/1/value'], self::list(self::paragraph($caps, $behind)), false);
    }

    public function testNamesAHeadingOfOnlyACrInANote(): void
    {
        $contents = [
            [[self::SOFT, self::CR], ['/0/0', '/0/0/0']],
            [[self::SOFT, self::CR, self::SOFT], ['/0/0', '/0/0/0', '/0/0/2']],
            [['{"type":"text","value":"\n\r"}'], ['/0/0', '/0/0/0/value']],
            [['{"type":"text","value":"\n\r\n"}'], ['/0/0/0/value']],
        ];
        foreach ($contents as [$children, $lost]) {
            $heading = '{"type":"heading","level":2,"children":[' . implode(',', $children) . ']}';
            $note = '{"type":"footnote","namespace":"footnote","key":"n","children":[' . $heading . ']}';
            $this->assertWritten("[^n]: == \r\n", $lost, $note, false);
        }
    }

    public function testReportsNoAttributesThatReadBackInASection(): void
    {
        $paragraph = '{"type":"paragraph","attrs":{"id":"x"},"children":[{"type":"text","value":"\r\nb"}]}';
        $this->assertWritten("- {#x}\n  b\n", ['/0/0/0', '/0/0/0/0/0/value'], self::list(self::block('section', $paragraph)));
    }

    public function testKeepsANoteWhoseContentStandsBehindACr(): void
    {
        $note = static fn (string $content): string => '{"type":"footnote","namespace":"footnote","key":"n","children":[' . $content . ']}';
        $this->assertWritten("[^n]: a\n", ['/0/0', '/0/0/0'], $note(self::paragraph(self::CR) . ',' . self::A));
        $this->assertWritten("[^n]: \r\n", ['/0', '/0/0/0'], $note(self::paragraph(self::CR)), false);
        $heading = '{"type":"heading","level":2,"children":[' . self::CR . ']}';
        $this->assertWritten("[^n]: == \r\n", ['/0/0', '/0/1'], $note(self::block('paragraph', '') . ',' . $heading), false);
    }

    public function testTakesALineOfACrInFrontOfAHeading(): void
    {
        $heading = '{"type":"heading","level":2,"children":[' . self::CR . ',' . self::SOFT . ',{"type":"text","value":"b"}]}';
        $this->assertWritten("- == b\n- a\n", ['/0/0/0/0/value', '/0/0/0/1'], self::list($heading, self::A));
    }

    /**
     * No comment stands in for the content of a note (C2-W-057), so what keeps the note stays (carve#8959).
     *
     * @param string $source
     * @param list<string> $lost
     * @param string $content
     */
    #[DataProvider('notes')]
    public function testKeepsTheDefinitionOfANote(string $source, array $lost, string $content): void
    {
        $note = '{"type":"footnote","namespace":"footnote","key":"n","children":[' . $content . ']}';
        $this->assertWritten($source, $lost, $note, false);
        self::assertSame(NodeType::Footnote, Carve::parse($source)->children[0]->type());
    }

    /**
     * C2-W-117: the attributes read back once the blocks in front of the paragraph are left out, so no report names them.
     */
    public function testReportsNoAttributesBehindABlockThatIsLeftOut(): void
    {
        $x = '{"type":"paragraph","attrs":{"id":"x"},"children":[{"type":"text","value":"\r\na"}]}';
        $cr = self::paragraph(self::CR);
        $heading = '{"type":"heading","level":1,"children":[' . self::CR . ']}';
        $leads = [
            [$cr, ['/0/0/0', '/0/0/0/0', '/0/0/1/0/value']],
            [self::block('section', $cr), ['/0/0/0', '/0/0/0/0', '/0/0/0/0/0', '/0/0/1/0/value']],
            [$heading, ['/0/0/0', '/0/0/1/0/value']],
        ];
        foreach ($leads as [$lead, $lost]) {
            $this->assertWritten("- {#x}\n  a\n", $lost, self::list($lead . ',' . $x));
        }
    }

    public function testTakesTheLineOfACrInATextThatEndsInACr(): void
    {
        $texts = '"children":[{"type":"text","value":"\r\n\r"},{"type":"text","value":"b"}]}';
        $this->assertWritten("- == \rb\n", ['/0/0/0/0/value'], self::list('{"type":"heading","level":2,' . $texts), false);
        $this->assertWritten("- \rb\n- a\n", ['/0/0/0/0/value'], self::list('{"type":"paragraph",' . $texts, self::A), false);
        $attributed = '{"type":"paragraph","attrs":{"id":"x"},' . $texts;
        $this->assertWritten("- {#x}\n  \rb\n", ['/0/0/0/0/value'], self::list($attributed), false);
    }

    public function testKeepsTheCrInFrontOfATextWithMetadata(): void
    {
        $heading = '{"type":"heading","level":2,"children":[{"type":"text","value":"\n\r"},'
            . '{"type":"text","value":"","metadata":{"title":[{"type":"text","value":"q"}]}},{"type":"text","value":"a"}]}';
        $this->assertWritten("- == \ra\n", ['/0/0/0/0/value', '/0/0/0/1/metadata'], self::list($heading), false);
    }

    /**
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function notes(): iterable
    {
        $x = '{"type":"paragraph","attrs":{"id":"x"},"children":[' . self::CR . ']}';
        $kept = "[^n]: {#x}\n  \r\n";

        yield 'attributes behind a soft break' => [
            $kept, ['/0/0', '/0/0/0', '/0/1/attrs', '/0/1/0/value'], self::paragraph(self::SOFT) . ',' . $x,
        ];

        yield 'attributes behind a CR' => [
            $kept, ['/0/0', '/0/0/0', '/0/1/attrs', '/0/1/0/value'], self::paragraph(self::CR) . ',' . $x,
        ];

        yield 'attributes' => [$kept, ['/0/0/attrs', '/0/0/0/value'], $x];
        yield 'attributes in a section' => [$kept, ['/0/0', '/0/0/0/attrs', '/0/0/0/0/value'], self::block('section', $x)];
        yield 'attributes in front of content' => ["[^n]: a\n", ['/0/0'], $x . ',' . self::A];
        yield 'language' => [
            "[^n]: {:de}\n  \r\n", ['/0/0/lang', '/0/0/0/value'], str_replace('"attrs":{"id":"x"}', '"lang":"de"', $x),
        ];

        $ruby = self::paragraph('{"type":"ruby","pairs":[]}');

        yield 'attributes in front of an empty ruby' => [$kept, ['/0/0/attrs', '/0/0/0/value', '/0/1/0'], $x . ',' . $ruby];
        yield 'attributes behind an empty ruby' => [$kept, ['/0/0', '/0/0/0', '/0/1/attrs', '/0/1/0/value'], $ruby . ',' . $x];
        yield 'content behind an empty ruby' => ["[^n]: a\n", ['/0/0', '/0/1', '/0/1/0'], $x . ',' . $ruby . ',' . self::A];

        $bare = str_replace(self::CR, '{"type":"ruby","pairs":[]}', $x);

        yield 'attributes of an empty ruby' => ["[^n]: {#x}\n", ['/0/0/attrs', '/0/0/0'], $bare];
        yield 'attributes of an empty ruby behind an empty paragraph' => [
            "[^n]: {#x}\n", ['/0/0', '/0/1/attrs', '/0/1/0'], self::block('paragraph', '') . ',' . $bare,
        ];

        yield 'attributes of an empty ruby behind a CR' => [
            "[^n]: {#x}\n", ['/0/0', '/0/0/0', '/0/1/attrs', '/0/1/0'], self::paragraph(self::CR) . ',' . $bare,
        ];

        yield 'attributes above two lines of a CR' => [
            $kept,
            ['/0/0/attrs', '/0/0/0/value', '/0/0/1', '/0/0/2/value'],
            str_replace(self::CR, self::CR . ',' . self::SOFT . ',' . self::CR, $x),
        ];

        $heading = '{"type":"heading","level":2,"children":[{"type":"text","value":"\r\n"}]}';
        $caps = self::block('small_caps', self::SOFT . ',{"type":"text","value":"\r\n\r\n"},' . self::CR);

        yield 'lines of a CR in small caps in front of the text of a heading' => [
            "[^n]: == \rb\n", ['/0/0/0', '/0/0/0/1/value'],
            '{"type":"heading","level":2,"children":[' . $caps . ',{"type":"text","value":"b"}]}',
        ];

        yield 'a CRLF in a heading' => ["[^n]: == \r\n", ['/0/0/0/value'], $heading];
    }

    public function testKeepsANoteBesideARefusedSource(): void
    {
        $extension = '{"type":"block_extension","name":"x.y","version":"1","children":[],"source":{"form":"fence","name":"zz","body":"q"},'
            . '"fallback":[' . self::paragraph(self::CR) . ']}';
        $x = '{"type":"paragraph","attrs":{"id":"x"},"children":[' . self::CR . ']}';
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(
            '{"type":"document","astVersion":"3.0","extensions":[{"name":"x.y","version":"1","required":false,"slots":[]}],"children":'
            . '[{"type":"footnote","namespace":"footnote","key":"n","children":[' . $x . ',' . $extension . ']}]}',
        ));
        self::assertSame("[^n]: {#x}\n  \r\n\n  \r\n", $written->source);
    }

    /**
     * @param string $source
     * @param list<string> $lost The paths of the losses without `children`.
     * @param string $blocks
     * @param bool $isStable Whether the source holds no CR, so it formats as it stands.
     */
    private function assertWritten(string $source, array $lost, string $blocks, bool $isStable = true): void
    {
        $written = Carve::writeWithDiagnostics(
            Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[' . $blocks . ']}'),
        );

        self::assertSame($source, $written->source);
        self::assertSame($lost, array_map(
            static fn (Diagnostic $entry): string => str_replace('/children', '', (string)$entry->path),
            $written->diagnostics,
        ));
        if ($isStable) {
            self::assertSame($source, Carve::format($source));
            self::assertNotSame(NodeType::Paragraph, Carve::parse($source)->children[0]->type());
        }
    }

    private static function list(string ...$items): string
    {
        $items = array_map(static fn (string $content): string => self::block('list_item', $content), $items);

        return '{"type":"list","marker":{"kind":"bullet","char":"-"},"spacing":"tight","children":[' . implode(',', $items) . ']}';
    }

    private static function paragraph(string ...$children): string
    {
        return self::block('paragraph', implode(',', $children));
    }

    private static function term(string $text): string
    {
        return self::block('definition_term', '{"type":"text","value":"' . $text . '"}');
    }

    private static function block(string $type, string $children): string
    {
        return '{"type":"' . $type . '","children":[' . $children . ']}';
    }
}
