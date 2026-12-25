<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-057: an item, a description or a term without content is written as its marker and an empty comment (carve#8802).
 */
final class EmptyBodies8802Test extends TestCase
{
    /**
     * @var string
     */
    private const A = '{"type":"paragraph","children":[{"type":"text","value":"a"}]}';

    /**
     * @var string
     */
    private const SOFT = '{"type":"soft_break"}';

    /**
     * @var string
     */
    private const EXTENSION = '"extensions":[{"name":"x.y","version":"1","required":false,"slots":[]}],';

    /**
     * @return iterable<string, array{string, list<string>}> The content, and what it reports below the body.
     */
    public static function contents(): iterable
    {
        yield 'no child' => ['', []];
        yield 'an empty paragraph' => ['{"type":"paragraph","children":[]}', ['/0']];
        yield 'an empty heading' => ['{"type":"heading","level":1,"children":[]}', ['/0']];
        yield 'a heading of a soft break' => ['{"type":"heading","level":1,"children":[' . self::SOFT . ']}', ['/0']];
        yield 'a paragraph of a soft break' => ['{"type":"paragraph","children":[' . self::SOFT . ']}', ['/0/0']];
        yield 'a paragraph of blanks' => ['{"type":"paragraph","children":[{"type":"text","value":" "}]}', ['/0']];
    }

    /**
     * @param string $content
     * @param list<string> $held
     */
    #[DataProvider('contents')]
    public function testWritesACommentInAnItemAndADescription(string $content, array $held): void
    {
        $at = static fn (string $path): array => [$path, ...array_map(static fn (string $below): string => $path . $below, $held)];
        $empty = self::item($content);
        $this->assertWritten("- %%\n- a\n", $at('/0/0'), self::list($empty, self::item(self::A)));
        $this->assertWritten("- a\n- %%\n- a\n", $at('/0/1'), self::list(self::item(self::A), $empty, self::item(self::A)));
        $this->assertWritten("- %%\n", $at('/0/0'), self::list($empty));
        $this->assertWritten(
            ":: t\n: %%\n:: u\n",
            $at('/0/1'),
            self::definitions(
                self::term('{"type":"text","value":"t"}'),
                self::description($content),
                self::term('{"type":"text","value":"u"}'),
            ),
        );
    }

    public function testWritesACommentInATermWhoseLossCoversWhatItHeld(): void
    {
        foreach (['', '{"type":"text","value":""}', self::SOFT] as $content) {
            $this->assertWritten(":: %%\n: a\n", ['/0/0'], self::definitions(self::term($content), self::description(self::A)));
        }
    }

    public function testKeepsWhatStandsAroundTheBody(): void
    {
        $nested = self::list(self::item(self::A . ',' . self::list(self::item(''))), self::item(self::A));
        $this->assertWritten("> - a\n>   - %%\n> - a\n", ['/0/0/0/1/0'], '{"type":"block_quote","children":[' . $nested . ']}');
        $loose = str_replace('"tight"', '"loose"', self::list(self::item(self::A), self::item(''), self::item(self::A)));
        $this->assertWritten("- a\n\n- %%\n\n- a\n", ['/0/1'], $loose);
        $task = '{"type":"list_item","task":{"mark":"x"},"children":[]}';
        $this->assertWritten("- [x] %%\n- a\n", ['/0/0'], self::list($task, self::item(self::A)));
    }

    public function testWritesACommentForAnEmptyFallback(): void
    {
        $extension = '{"type":"block_extension","name":"x.y","version":"1","children":[],"fallback":[{"type":"paragraph","children":[]}]}';
        $this->assertWritten(
            "- %%\n- a\n",
            ['/0/0', '/0/0/0', '/0/0/0/fallback/0'],
            self::list(self::item($extension), self::item(self::A)),
            '"extensions":[{"name":"x.y","version":"1","required":false,"slots":[]}],',
        );
    }

    public function testLeavesOutAnEmptyHeadingAnywhereElse(): void
    {
        $heading = '{"type":"heading","level":1,"children":[]}';
        $this->assertWritten("> a\n", ['/0/0'], '{"type":"block_quote","children":[' . $heading . ',' . self::A . ']}');
        $this->assertWritten("- a\n", ['/0/0/0'], self::list(self::item($heading . ',' . self::A)));
    }

    public function testNamesWhatTheBodyHeld(): void
    {
        $text = '{"type":"text","value":" ","attrs":{"id":"b"}}';
        $extension = self::inline('[' . self::SOFT . ']');
        $this->assertWritten(
            "- %%\n- a\n",
            ['/0/0', '/0/0/0', '/0/0/0/0/attrs'],
            self::list(self::item('{"type":"paragraph","children":[' . $text . ']}'), self::item(self::A)),
        );
        $this->assertWritten(
            "- %%\n- a\n",
            ['/0/0', '/0/0/0/0', '/0/0/0/0/fallback/0'],
            self::list(self::item('{"type":"paragraph","children":[' . $extension . ']}'), self::item(self::A)),
            self::EXTENSION,
        );
    }

    /**
     * The fallback that leaves the item empty does not take the sources beside it along.
     */
    public function testKeepsTheOtherSources(): void
    {
        $refused = '{"type":"block_extension","name":"x.y","version":"1","children":[],"fallback":[],'
            . '"source":{"form":"div","name":"foo","body":":::\\nq\\n"}}';
        $paragraph = '{"type":"paragraph","children":[%s]}';
        $core = self::inline('[{"type":"text","value":"F"}]', '{"form":"inline","name":"kbd","body":"b"}');
        $this->assertWritten(
            "wF\n\n- %%\n",
            ['/0/1', '/1/0', '/1/0/0'],
            sprintf($paragraph, '{"type":"text","value":"w"},' . $core) . ',' . self::list(self::item($refused)),
            self::EXTENSION,
        );
        $wiki = self::inline('[{"type":"text","value":"h"}]', '{"form":"inline","name":"wiki","body":"a"}');
        $this->assertWritten(
            "- %%\n- :wiki[a]\n",
            ['/0/0', '/0/0/0'],
            self::list(self::item($refused), self::item(sprintf($paragraph, $wiki))),
            self::EXTENSION,
        );
    }

    /**
     * @param string $source
     * @param list<string> $lost The paths of the losses without `children`.
     * @param string $block
     * @param string $root
     */
    private function assertWritten(string $source, array $lost, string $block, string $root = ''): void
    {
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0",' . $root . '"children":[' . $block . ']}');
        $written = Carve::writeWithDiagnostics($tree);

        self::assertSame($source, $written->source);
        self::assertSame($lost, array_map(
            static fn (Diagnostic $entry): string => str_replace('/children', '', (string)$entry->path),
            $written->diagnostics,
        ));
        self::assertSame($source, Carve::format($source));
    }

    private static function list(string ...$items): string
    {
        return '{"type":"list","marker":{"kind":"bullet","char":"-"},"spacing":"tight","children":[' . implode(',', $items) . ']}';
    }

    private static function inline(string $fallback, ?string $source = null): string
    {
        return '{"type":"inline_extension","name":"x.y","version":"1","children":[],"fallback":' . $fallback
            . ($source === null ? '' : ',"source":' . $source) . '}';
    }

    private static function item(string $content): string
    {
        return '{"type":"list_item","children":[' . $content . ']}';
    }

    private static function definitions(string ...$entries): string
    {
        return '{"type":"definition_list","children":[' . implode(',', $entries) . ']}';
    }

    private static function term(string $content): string
    {
        return '{"type":"definition_term","children":[' . $content . ']}';
    }

    private static function description(string $content): string
    {
        return '{"type":"definition_description","children":[' . $content . ']}';
    }
}
