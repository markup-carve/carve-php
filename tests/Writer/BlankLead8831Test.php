<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\UnusedExtensionList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: the first block that is written takes the place behind the marker of an item or a description (carve#8831,
 * carve#8838).
 */
final class BlankLead8831Test extends TestCase
{
    /**
     * @var string
     */
    private const B = '{"type":"paragraph","children":[{"type":"text","value":"b"}]}';

    /**
     * @var string
     */
    private const Z = '{"type":"paragraph","children":[{"type":"text","value":"z"}]}';

    /**
     * @var string
     */
    private const PAIR = '{"type":"paragraph","children":[{"type":"strong","children":[]}]}';

    /**
     * @var string
     */
    private const SOFT = '{"type":"paragraph","children":[{"type":"soft_break"}]}';

    /**
     * @var string
     */
    private const HEADING = '{"type":"heading","level":2,"children":[]}';

    /**
     * @return iterable<string, array{string, list<string>}> The blocks, and what they report below the body.
     */
    public static function leads(): iterable
    {
        yield 'an empty pair' => [self::PAIR, ['/0', '/0/0']];
        yield 'a soft break' => [self::SOFT, ['/0', '/0/0']];
        yield 'an empty text' => ['{"type":"paragraph","children":[{"type":"text","value":""}]}', ['/0']];
        yield 'no children' => ['{"type":"paragraph","children":[]}', ['/0']];
        yield 'an empty heading' => [self::HEADING, ['/0']];
        yield 'two blank paragraphs' => [self::PAIR . ',' . self::SOFT, ['/0', '/0/0', '/1', '/1/0']];
        yield 'a blank paragraph and an empty heading' => [self::PAIR . ',' . self::HEADING, ['/0', '/0/0', '/1']];
        yield 'an extension around an empty pair' => [self::extension(self::PAIR), ['/0', '/0/fallback/0', '/0/fallback/0/0']];
    }

    /**
     * @param string $lead
     * @param list<string> $lost
     */
    #[DataProvider('leads')]
    public function testKeepsThePlaceOfTheBody(string $lead, array $lost): void
    {
        $at = static fn (string $path): array => array_map(static fn (string $below): string => $path . $below, $lost);
        $body = $lead . ',' . self::B;
        $this->assertWritten(":: t\n: b\n:: u\n: z\n", $at('/0/1'), self::block('definition_list', implode(',', [
            self::term('t'), self::block('definition_description', $body),
            self::term('u'), self::block('definition_description', self::Z),
        ])));
        $this->assertWritten("- b\n- z\n", $at('/0/0'), self::list([$body, self::Z]));
        $this->assertWritten("- z\n- b\n", $at('/0/1'), self::list([self::Z, $body]));
        $this->assertWritten("- z\n\n- b\n\n- z\n", $at('/0/1'), self::list([self::Z, $body, self::Z], 'loose'));
        $ordered = '{"kind":"ordered","style":"1","delimiter":")","start":2}';
        $this->assertWritten("2) b\n3) z\n", $at('/0/0'), self::list([$body, self::Z], 'tight', $ordered));
        $item = self::block('list_item', $body);
        $task = '{"type":"list_item","task":{"mark":"x"},"children":[' . $body . ']}';
        $tasks = str_replace($item, $task, self::list([$body, self::Z]));
        $this->assertWritten("- [x] b\n- z\n", $at('/0/0'), $tasks);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function followers(): iterable
    {
        yield 'list' => [self::list([self::B]), "- - b\n- z\n"];
        yield 'quote' => [self::block('block_quote', self::B), "- > b\n- z\n"];
        yield 'code block' => ['{"type":"code_block","value":"c\\n"}', "- ```\n  c\n  ```\n- z\n"];
        yield 'heading' => ['{"type":"heading","level":2,"children":[{"type":"text","value":"b"}]}', "- == b\n- z\n"];
        yield 'paragraph and list' => [self::B . ',' . self::list([self::Z]), "- b\n  - z\n- z\n"];
    }

    #[DataProvider('followers')]
    public function testPutsAnyBlockBehindTheMarker(string $blocks, string $source): void
    {
        $this->assertWritten($source, ['/0/0/0', '/0/0/0/0'], self::list([self::PAIR . ',' . $blocks, self::Z]));
    }

    public function testNamesTheLossesBelowWhereTheSuppliedTreeHasThem(): void
    {
        $last = '{"type":"paragraph","children":[{"type":"text","value":"c"},{"type":"strong","children":[]}]}';
        $inner = self::list([self::SOFT . ',' . self::B, '', $last]);
        $this->assertWritten(
            "- b\n  - b\n  - %%\n  - c\n- z\n",
            ['/0/0/0', '/0/0/0/0', '/0/0/2/0/0', '/0/0/2/0/0/0', '/0/0/2/1', '/0/0/2/2/0/1'],
            self::list([self::PAIR . ',' . self::B . ',' . $inner, self::Z]),
        );
    }

    public function testNamesTheFieldsOfATextInTheBlankBlock(): void
    {
        $lead = '{"type":"paragraph","children":[{"type":"text","value":"","attrs":{"id":"k"}},{"type":"strong","children":[]}]}';
        $this->assertWritten("- b\n- z\n", ['/0/0/0', '/0/0/0/0/attrs', '/0/0/0/1'], self::list([$lead . ',' . self::B, self::Z]));
    }

    public function testTakesTheFirstContentOfAnExtensionThatGivesItsFallback(): void
    {
        $this->assertWritten(
            "- b\n- z\n",
            ['/0/0/0', '/0/0/0/fallback/0', '/0/0/0/fallback/0/0'],
            self::list([self::extension(self::PAIR . ',' . self::B), self::Z]),
        );
    }

    public function testTakesTheFirstContentOfASection(): void
    {
        $lost = ['/0/0/0', '/0/0/0/0', '/0/0/0/0/0'];
        $blank = self::block('section', self::PAIR);
        $this->assertWritten("- b\n- z\n", $lost, self::list([$blank . ',' . self::B, self::Z]));
        $this->assertWritten("- b\n- z\n", $lost, self::list([self::block('section', self::PAIR . ',' . self::B), self::Z]));
        $this->assertWritten("- %%\n- z\n", ['/0/0', '/0/0/0', '/0/0/0/0/0'], self::list([$blank, self::Z]));
    }

    public function testReportsAnExtensionWhoseSourceGivesWayToAFallbackWithSuchABody(): void
    {
        $blank = self::block('paragraph', '');
        $own = rtrim(self::extension($blank . ',' . self::list([$blank . ',' . self::B])), '}');
        $own .= ',"source":{"form":"leaf","name":"demo","body":"x\\n"}}';
        $this->assertWritten("- b\n", ['/0', '/0/fallback/0', '/0/fallback/1/0/0'], $own);
    }

    /**
     * @return iterable<string, array{string, string, list<string>}> Inline content, what is written of it, and what it reports.
     */
    public static function breaks(): iterable
    {
        $soft = '{"type":"soft_break"}';
        $pair = '{"type":"strong","children":[]}';
        $caps = static fn (string $content): string => self::block('small_caps', $content);
        $a = self::text('a');
        $newline = self::text('\n');

        yield 'a soft break' => [$soft . ',' . $a, 'a', ['/0']];
        yield 'two soft breaks' => [$soft . ',' . $soft . ',' . $a, 'a', ['/0', '/1']];
        yield 'a line feed' => [self::text('\na'), 'a', ['/0/value']];
        yield 'two line feeds' => [self::text(' \n\na'), 'a', ['/0/value']];
        yield 'a text of a line feed' => [$newline . ',' . $a, 'a', ['/0/value']];
        yield 'a soft break and a line feed' => [$soft . ',' . self::text('\na'), 'a', ['/0', '/1/value']];
        yield 'a blank and a soft break' => [self::text(' ') . ',' . $soft . ',' . $a, 'a', ['/1']];
        yield 'an empty pair and a soft break' => [$pair . ',' . $soft . ',' . $a, 'a', ['/0', '/1']];
        yield 'a soft break and an empty pair' => [$soft . ',' . $pair . ',' . $a, 'a', ['/0', '/1']];
        yield 'a soft break before a mark' => [$soft . ',' . self::block('strong', $a), '*a*', ['/0']];
        yield 'a line feed before a text to escape' => [self::text('\n*b*'), '\*b*', ['/0/value']];
        yield 'a soft break in small caps' => [$caps($soft . ',' . $a), 'a', ['/0']];
        yield 'a soft break in small caps before a text' => [$caps($soft) . ',' . $a, 'a', ['/0']];
        yield 'a line feed in small caps' => [$caps(self::text('\na')), 'a', ['/0', '/0/0/value']];
        yield 'a line feed in an extension before a text' => [self::inline($newline) . ',' . $a, 'a', ['/0', '/0/fallback/0/value']];
        yield 'a soft break in an extension' => [self::inline($soft . ',' . $a), 'a', ['/0', '/0/fallback/0']];
        yield 'a soft break in an extension whose source gives way' => [
            self::inline($soft . ',' . $a, ',"source":{"form":"inline","name":"kbd","body":"a]"}'), 'a', ['/0', '/0/fallback/0'],
        ];
    }

    /**
     * @param string $content
     * @param string $written
     * @param list<string> $lost
     */
    #[DataProvider('breaks')]
    public function testTakesOutTheBreaksThatOpenTheFirstContent(string $content, string $written, array $lost): void
    {
        $at = static fn (string $path): array => array_map(static fn (string $below): string => $path . $below, $lost);
        $body = self::block('paragraph', $content);
        $this->assertWritten("- $written\n- z\n", $at('/0/0/0'), self::list([$body, self::Z]));
        $ordered = '{"kind":"ordered","style":"1","delimiter":")","start":2}';
        $this->assertWritten("2) $written\n3) z\n", $at('/0/0/0'), self::list([$body, self::Z], 'tight', $ordered));
        $this->assertWritten(":: t\n: $written\n:: u\n: z\n", $at('/0/1/0'), self::block('definition_list', implode(',', [
            self::term('t'), self::block('definition_description', $body),
            self::term('u'), self::block('definition_description', self::Z),
        ])));
        $heading = '{"type":"heading","level":2,"children":[' . $content . ']}';
        $this->assertWritten("- == $written\n- z\n", $at('/0/0/0'), self::list([$heading, self::Z]));
        $this->assertWritten("- - $written\n- z\n", $at('/0/0/0/0/0'), self::list([self::list([$body]), self::Z]));
        $blank = self::block('paragraph', '');
        $this->assertWritten("- $written\n- z\n", ['/0/0/0', ...$at('/0/0/1')], self::list([$blank . ',' . $body, self::Z]));
    }

    public function testKeepsAnyOtherBreak(): void
    {
        $soft = '{"type":"soft_break"}';
        $further = implode(',', [$soft, self::text('a'), $soft, self::text('b')]);
        $this->assertWritten("- a\n  b\n", ['/0/0/0/0'], self::list([self::block('paragraph', $further)]));
        $mark = self::block('strong', $soft . ',' . self::text('a'));
        $this->assertWritten("- {*\n  a*}\n", [], self::list([self::block('paragraph', $mark)]));
        $hard = '{"type":"hard_break"},' . self::text('a');
        $this->assertWritten("- \\\n  a\n", [], self::list([self::block('paragraph', $hard)]));
    }

    public function testNamesTheFieldsOfATextThatIsLeftOut(): void
    {
        $content = '{"type":"text","value":"\n","attrs":{"id":"k"}},{"type":"soft_break"},' . self::text('a')
            . ',{"type":"strong","children":[]}';
        $this->assertWritten(
            "- a\n  - %%\n",
            ['/0/0/0/0/attrs', '/0/0/0/0/value', '/0/0/0/1', '/0/0/0/3', '/0/0/1/0'],
            self::list([self::block('paragraph', $content) . ',' . self::list([''])]),
        );
    }

    public function testCommentsABodyThatIsEmptyOnceASourceGivesWay(): void
    {
        $own = self::inline('', ',"source":{"form":"inline","name":"kbd","body":"a]"}');
        $blank = self::block('paragraph', '');
        $this->assertWritten(
            "- %%\n- z\n",
            ['/0/0', '/0/0/0', '/0/0/1/0'],
            self::list([$blank . ',' . self::block('paragraph', $own), self::Z]),
        );
    }

    /**
     * @param string $source
     * @param list<string> $lost The paths of the losses without `children`.
     * @param string $block
     */
    private function assertWritten(string $source, array $lost, string $block): void
    {
        $extensions = '"extensions":[{"name":"x.y","version":"1","required":false,"slots":[]}],';
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0",' . $extensions . '"children":[' . $block . ']}');
        $written = Carve::writeWithDiagnostics($tree);

        self::assertSame($source, $written->source);
        self::assertSame([...UnusedExtensionList::losses($block), ...$lost], array_map(
            static fn (Diagnostic $entry): string => str_replace('/children', '', (string)$entry->path),
            $written->diagnostics,
        ));
        self::assertSame($source, Carve::format($source));
    }

    private static function block(string $type, string $children): string
    {
        return '{"type":"' . $type . '","children":[' . $children . ']}';
    }

    /**
     * @param list<string> $items The blocks of each item.
     * @param string $spacing
     * @param string $marker
     */
    private static function list(array $items, string $spacing = 'tight', string $marker = '{"kind":"bullet","char":"-"}'): string
    {
        $items = array_map(static fn (string $blocks): string => self::block('list_item', $blocks), $items);

        return '{"type":"list","marker":' . $marker . ',"spacing":"' . $spacing . '","children":[' . implode(',', $items) . ']}';
    }

    private static function term(string $text): string
    {
        return self::block('definition_term', '{"type":"text","value":"' . $text . '"}');
    }

    private static function extension(string $fallback): string
    {
        return '{"type":"block_extension","name":"x.y","version":"1","children":[],"fallback":[' . $fallback . ']}';
    }

    /**
     * @param string $value The text as it stands in JSON.
     */
    private static function text(string $value): string
    {
        return '{"type":"text","value":"' . $value . '"}';
    }

    private static function inline(string $fallback, string $source = ''): string
    {
        return '{"type":"inline_extension","name":"x.y","version":"1","children":[],"fallback":[' . $fallback . ']' . $source . '}';
    }
}
