<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Metadata;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-133: a paragraph that loses a node in a repair pass costs its rounds once, however often it stands in the
 * document, and each copy reports its own loss.
 */
final class RepeatedLossyGroupsTest extends TestCase
{
    /**
     * @var string
     */
    private const LABEL = '^[[\\]*^*[^][^][]';

    public function testRepeatedParagraphsTakeTheRepairOfTheFirst(): void
    {
        $once = Carve::writeWithDiagnostics(Carve::parse(self::LABEL . "\n"));
        $few = Carve::parse(str_repeat(self::LABEL . "\n\n", 8));
        $many = Carve::parse(str_repeat(self::LABEL . "\n\n", 120));
        $written = Carve::writeWithDiagnostics($many);

        self::assertSame([], $written->diagnostics);
        self::assertSame(implode("\n", array_fill(0, 120, $once->source)), $written->source);
        // Factor 1: the 112 further copies cost less than the first eight; rerun rounds cost about seven times as much.
        $growth = Linearity::excess(static fn () => Carve::write($few), static fn () => Carve::write($many), 1, 1);
        self::assertLessThanOrEqual(Linearity::LIMIT, $growth);
    }

    /**
     * carve-php#7690: the paragraphs have one print and two outlines.
     */
    public function testCopiesWithTwoTextSplitsAreRepairedOnceEach(): void
    {
        $paragraph = Carve::parse(self::LABEL . "\n", null, false)->children[0];
        self::assertInstanceOf(Paragraph::class, $paragraph);
        $text = $paragraph->children[0];
        self::assertInstanceOf(Text::class, $text);
        $split = $paragraph->withChildren([
            new Text(substr($text->value, 0, 2)),
            new Text(substr($text->value, 2)),
            ...array_slice($paragraph->children, 1),
        ]);
        $tree = static fn (int $pairs): Document => new Document(array_merge(...array_fill(0, $pairs, [$paragraph, $split])));
        // At these sizes the growth is about 2, and about 4.5 where each copy runs its rounds again.
        [$few, $many] = [$tree(4), $tree(30)];

        $growth = Linearity::excess(static fn () => Carve::write($few), static fn () => Carve::write($many), 1, 1);
        self::assertLessThanOrEqual(Linearity::LIMIT, $growth);
    }

    public function testEachCopyReportsItsOwnLoss(): void
    {
        // C2-W-117, C2-W-124: math with a blank line has no spelling, and the mark around it is not named for it.
        $paragraph = '{"type":"paragraph","children":[{"type":"text","value":"^[^][]"},'
            . '{"type":"strong","children":[{"type":"math","display":false,"value":"b\n\nc"},{"type":"text","value":"{"}]}]}';
        $tree = '{"type":"document","astVersion":"3.0","children":[' . implode(',', array_fill(0, 3, $paragraph)) . ']}';
        $written = Carve::writeWithDiagnostics(Carve::decodeTree($tree));

        self::assertSame(implode("\n", array_fill(0, 3, "^\\[^]\\[]*\$`b\n\nc`\\{*\n")), $written->source);
        self::assertSame(
            ['/children/0/children/1/children/0', '/children/1/children/1/children/0', '/children/2/children/1/children/0'],
            array_map(static fn ($entry): ?string => $entry->path, $written->diagnostics),
        );
    }

    public function testACopyWithSplitTextReportsTheSameNode(): void
    {
        $paragraph = static fn (string ...$texts): string => '{"type":"paragraph","children":['
            . implode('', array_map(static fn (string $text): string => '{"type":"text","value":"' . $text . '"},', $texts))
            . '{"type":"strong","children":[{"type":"math","display":false,"value":"b\n\nc"},{"type":"text","value":"{"}]}]}';
        $children = [$paragraph('^[^][]'), $paragraph('^[^][]'), $paragraph('^', '[^][]')];
        $tree = '{"type":"document","astVersion":"3.0","children":[' . implode(',', $children) . ']}';
        $written = Carve::writeWithDiagnostics(Carve::decodeTree($tree));

        self::assertSame(
            ['/children/0/children/1/children/0', '/children/1/children/1/children/0', '/children/2/children/2/children/0'],
            array_map(static fn ($entry): ?string => $entry->path, $written->diagnostics),
        );
    }

    public function testACopyWithOtherFieldsOnJoinedTextReportsItsOwnLoss(): void
    {
        $table = Carve::parse("| x %% note |\n", null, false);
        $plain = new Paragraph([new Text(' '), new Text('a')]);
        $dated = new Paragraph([new Text(' '), new Text('a', metadata: new Metadata(date: '2021'))]);
        foreach ([[$plain, $dated, 2], [$dated, $plain, 1]] as [$first, $second, $at]) {
            $tree = $table->withChildren([$table->children[0], $first, $second]);
            $paths = array_map(static fn ($entry): ?string => $entry->path, Carve::writeWithDiagnostics($tree)->diagnostics);

            self::assertContains("/children/{$at}/children/1/metadata", $paths);
            self::assertNotContains('/children/' . (3 - $at) . '/children/1/metadata', $paths);
        }
    }

    public function testACopyWithARecordedExtensionBodyKeepsThatBody(): void
    {
        $core = '{"type":"inline_extension","name":"wiki","children":[{"type":"strong","children":[{"type":"text","value":"b"}]}]}';
        $recorded = '{"type":"inline_extension","name":"carve.wiki","version":"1","children":[],'
            . '"fallback":[{"type":"text","value":"different"}],"source":{"form":"inline","name":"wiki","body":"*b*"}}';
        $paragraph = static fn (string $extension): string => '{"type":"paragraph","children":[{"type":"text","value":"^[^][] "},'
            . '{"type":"strong","children":[' . $extension . ']},'
            . '{"type":"strong","children":[{"type":"math","display":false,"value":"b\n\nc"},{"type":"text","value":"{"}]}]}';
        $tree = '{"type":"document","astVersion":"3.0",'
            . '"extensions":[{"name":"carve.wiki","version":"1","required":false,"slots":[]}],"children":[{"type":"paragraph",'
            . '"children":[{"type":"text","value":"lead"}]},' . $paragraph($core) . ',' . $paragraph($recorded) . ']}';
        $written = Carve::writeWithDiagnostics(Carve::decodeTree($tree))->source;

        self::assertSame(1, substr_count($written, ':wiki[{*b*}]'));
        self::assertSame(1, substr_count($written, ':wiki[*b*]'));
    }

    public function testACopyWithoutSegmentsReportsNoLossOfThem(): void
    {
        $children = '"children":[{"type":"text","value":"^[^][]"},'
            . '{"type":"strong","children":[{"type":"math","display":false,"value":"b\n\nc"},{"type":"text","value":"{"}]}]}';
        $plain = '{"type":"paragraph",' . $children;
        $position = '{"startLine":1,"endLine":1,"startColumn":1,"endColumn":2,"startOffset":0,"endOffset":1}';
        $segmented = '{"type":"paragraph","segments":[' . $position . '],' . $children;
        $paths = [];
        foreach ([[$plain, $segmented, $plain], [$plain, $plain, $plain]] as $paragraphs) {
            $tree = '{"type":"document","astVersion":"3.0","children":[' . implode(',', $paragraphs) . ']}';
            $diagnostics = Carve::writeWithDiagnostics(Carve::decodeTree($tree))->diagnostics;
            $paths[] = array_values(array_filter(
                array_map(static fn ($entry): ?string => $entry->path, $diagnostics),
                static fn (?string $path): bool => str_starts_with((string)$path, '/children/2'),
            ));
        }

        self::assertSame($paths[1], $paths[0]);
    }
}
