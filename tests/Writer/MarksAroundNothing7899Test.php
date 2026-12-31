<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\UnusedExtensionList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: a pair, a heading or a caption around a node that writes nothing is left out and reported (carve-php#7899,
 * carve#8847).
 */
final class MarksAroundNothing7899Test extends TestCase
{
    /**
     * @var string
     */
    private const A = '{"type":"paragraph","children":[{"type":"text","value":"a"}]}';

    /**
     * @var string
     */
    private const BLANK = '{"type":"text","value":" "}';

    /**
     * @var string
     */
    private const CAPS = '{"type":"small_caps","children":[]}';

    /**
     * @return iterable<string, array{string, list<string>}> The content of the heading, and what it reports below it.
     */
    public static function headings(): iterable
    {
        yield 'small caps behind a blank' => [self::BLANK . ',' . self::CAPS, []];
        yield 'small caps between blanks' => [self::BLANK . ',' . self::CAPS . ',' . self::BLANK, []];
        yield 'an extension behind a blank' => [self::BLANK . ',' . self::extension(''), ['/1']];
        yield 'an extension around small caps' => [self::BLANK . ',' . self::extension(self::CAPS), ['/1', '/1/fallback/0']];
        yield 'a refused source' => [self::extension('', true), ['/0']];
        yield 'a pair around a refused source' => [self::pair('strong', self::extension('', true)), ['/0/0']];
        yield 'a pair behind a blank' => [self::BLANK . ',' . self::pair('strong', self::extension('')), ['/1', '/1/0']];
    }

    /**
     * @param string $content
     * @param list<string> $held
     */
    #[DataProvider('headings')]
    public function testLeavesTheHeadingOut(string $content, array $held): void
    {
        $losses = ['/1', ...array_map(static fn (string $below): string => '/1' . $below, $held)];
        $heading = '{"type":"heading","level":2,"children":[' . $content . ']}';
        $this->assertWritten("a\n\na\n", $losses, self::A . ',' . $heading . ',' . self::A);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function extensions(): iterable
    {
        yield 'without a source' => [self::extension(''), []];
        yield 'with a source that does not read back' => [self::extension('', true), []];
        yield 'around small caps' => [self::extension(self::CAPS), ['/fallback/0']];
        yield 'with a source that does not read back, around small caps' => [self::extension(self::CAPS, true), ['/fallback/0']];
    }

    /**
     * @param string $extension
     * @param list<string> $held
     */
    #[DataProvider('extensions')]
    public function testLeavesThePairOut(string $extension, array $held): void
    {
        $at = static fn (string $path): array => [$path, ...array_map(static fn (string $below): string => $path . $below, $held)];
        foreach (['strong', 'emphasis', 'underline', 'highlight', 'superscript', 'subscript', 'insert', 'delete'] as $type) {
            $content = '{"type":"text","value":"a "},' . self::pair($type, $extension) . ',{"type":"text","value":" b"}';
            $this->assertWritten("a  b\n", ['/0/1', ...$at('/0/1/0')], self::paragraph($content));
        }
        $this->assertWritten("a\n", $at('/0/1'), self::paragraph('{"type":"text","value":"a"},' . $extension));
        $item = self::item(self::paragraph(self::pair('strong', $extension)));
        $this->assertWritten("- %%\n", ['/0/0', '/0/0/0/0', ...$at('/0/0/0/0/0')], $item);
    }

    /**
     * @param string $extension
     * @param list<string> $held
     */
    #[DataProvider('extensions')]
    public function testLeavesTheCaptionOut(string $extension, array $held): void
    {
        foreach ([$extension, self::pair('strong', $extension), '{"type":"small_caps","children":[' . $extension . ']}'] as $content) {
            $image = '{"type":"paragraph","role":"image","children":[{"type":"image","src":"u","alt":"x"}],'
                . '"caption":{"type":"caption","children":[' . self::paragraph($content) . ']}}';
            $this->assertStringStartsWith("![x](u)\n", $this->write($image)[0]);
            $this->assertStringNotContainsString('^', $this->write($image)[0]);
            $this->assertContains('/0/caption', $this->write($image)[1]);
        }
    }

    /**
     * The marker of a footnote alone reads back as a paragraph.
     *
     * @param string $extension
     * @param list<string> $held
     */
    #[DataProvider('extensions')]
    public function testLosesTheFootnote(string $extension, array $held): void
    {
        $host = self::paragraph('{"type":"text","value":"a"},{"type":"footnote_ref","key":"n","namespace":"footnote"}');
        foreach (['/1/0/0' => $extension, '/1/0/0/0' => self::pair('strong', $extension)] as $path => $content) {
            $note = '{"type":"footnote","key":"n","namespace":"footnote","children":[' . self::paragraph($content) . ']}';
            $losses = ['/1', ...($content === $extension ? [] : ['/1/0/0']), $path];
            array_push($losses, ...array_map(static fn (string $below): string => $path . $below, $held));
            $this->assertWritten("a[^n]\n\n[^n]:\n", $losses, $host . ',' . $note);
        }
    }

    /**
     * @param string $extension
     * @param list<string> $held
     */
    #[DataProvider('extensions')]
    public function testKeepsTheBlockBehindIt(string $extension, array $held): void
    {
        $blocks = self::paragraph(self::pair('strong', $extension)) . ',' . self::A;
        $below = static fn (string $path): array => array_map(static fn (string $step): string => $path . $step, $held);
        $host = self::paragraph('{"type":"text","value":"a"},{"type":"footnote_ref","key":"n","namespace":"footnote"}');
        $note = '{"type":"footnote","key":"n","namespace":"footnote","children":[' . $blocks . ']}';
        $this->assertWritten("a[^n]\n\n[^n]: a\n", ['/1/0', '/1/0/0', '/1/0/0/0', ...$below('/1/0/0/0')], $host . ',' . $note);

        $quote = '{"type":"block_quote","children":[' . $blocks . ']}';
        $this->assertSame(['/0/0/0', '/0/0/0/0', ...$below('/0/0/0/0')], $this->write($quote)[1]);
    }

    public function testLeavesThePairOfALaterCaptionParagraphOut(): void
    {
        $image = '{"type":"paragraph","role":"image","children":[{"type":"image","src":"u","alt":"x"}],"caption":{"type":"caption",'
            . '"children":[' . self::A . ',' . self::paragraph(self::pair('strong', self::extension('', true))) . ']}}';
        $this->assertStringNotContainsString('*', $this->write($image)[0]);
        $this->assertContains('/0/caption/1/0', $this->write($image)[1]);
    }

    private static function extension(string $fallback, bool $isRefused = false): string
    {
        $source = $isRefused ? ',"source":{"form":"inline","name":"kbd","body":"a]"}' : '';

        return '{"type":"inline_extension","name":"x.y","version":"1","children":[],"fallback":[' . $fallback . ']' . $source . '}';
    }

    private static function pair(string $type, string $content): string
    {
        return '{"type":"' . $type . '","children":[' . $content . ']}';
    }

    private static function paragraph(string $content): string
    {
        return '{"type":"paragraph","children":[' . $content . ']}';
    }

    private static function item(string $block): string
    {
        return '{"type":"list","marker":{"kind":"bullet","char":"-"},"spacing":"tight","children":['
            . '{"type":"list_item","children":[' . $block . ']}]}';
    }

    /**
     * @param string $source
     * @param list<string> $losses The paths of the lost nodes without `children`.
     * @param string $blocks
     */
    private function assertWritten(string $source, array $losses, string $blocks): void
    {
        $this->assertSame([$source, [...UnusedExtensionList::losses($blocks), ...$losses]], $this->write($blocks));
        $this->assertSame($source, Carve::format($source));
    }

    /**
     * @return array{string, list<string>}
     */
    private function write(string $blocks): array
    {
        $tree = '{"type":"document","astVersion":"3.0","extensions":[{"name":"x.y","version":"1","required":false,"slots":[]}],'
            . '"children":[' . $blocks . ']}';
        $written = Carve::writeWithDiagnostics(Carve::decodeTree($tree));
        $paths = array_map(static function (Diagnostic $entry): string {
            self::assertSame($entry->path === '/extensions' ? 'field-unspellable' : 'structure-unspellable', $entry->code->value);

            return str_replace('/children', '', (string)$entry->path);
        }, $written->diagnostics);

        return [$written->source, $paths];
    }
}
