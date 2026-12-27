<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\HtmlParser;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The libxml fallback keeps the tag and attribute names the HTML tokenizer reads.
 */
final class LegacyTagNames7806Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string, array<string, string>}>
     */
    public static function tags(): iterable
    {
        yield 'the three of CC-9059' => ["<a|\nSee </#fig-x-a>.", 'a|', ['see' => '', '<' => '', '#fig-x-a' => '']];
        yield 'capital letters' => ['<A|B C|=D>x</a|b>', 'a|b', ['c|' => 'D']];
        yield 'letters outside ASCII' => ["<i\u{E9}>x</i\u{E9}>", "i\u{E9}", []];
        yield 'no void element' => ['<br|>x', 'br|', []];
        yield 'the first of two' => ['<i @a=1 @a=2>x</i>', 'i', ['@a' => '1']];
        yield 'after a quoted value' => ['<i a="x|"b|=\'>\'>x</i>', 'i', ['a' => 'x|', 'b|' => '>']];
        yield 'an equals sign first' => ['<i =a b>x</i>', 'i', ['=a' => '', 'b' => '']];
        yield 'below a slash' => ['<i a/b=c>x</i>', 'i', ['a' => '', 'b' => 'c']];
        yield 'a vertical tab in a value' => ["<i a=x\vb c|>x</i>", 'i', ['a' => "x\vb", 'c|' => '']];
        yield 'a vertical tab in an attribute name' => ["<i a\vb=1>x</i>", 'i', ["a\vb" => '1']];
        yield 'a vertical tab in a tag name' => ["<i\va b>x</i\va>", "i\va", ['b' => '']];
        yield 'a vertical tab beside the equals sign' => ["<i a\v=\vb>x</i>", 'i', ["a\v" => "\vb"]];
        yield 'a form feed as space' => ["<i\fa|\f=\f\"x y\"\fb=c\fd>x</i>", 'i', ['a|' => 'x y', 'b' => 'c', 'd' => '']];
        yield 'names libxml reads' => ['<x-y_z.1 a:b="|" c.d>x</x-y_z.1>', 'x-y_z.1', ['a:b' => '|', 'c.d' => '']];
    }

    /**
     * @param string $html
     * @param string $name
     * @param array<string, string> $attributes
     */
    #[DataProvider('tags')]
    public function testKeepsTheNames(string $html, string $name, array $attributes): void
    {
        $element = HtmlParser::parse($html, true)->children[0];
        self::assertSame($name, $element->name);
        self::assertSame($attributes, $element->attrs);
        self::assertCount(1, $element->children);
    }

    public function testLeavesTextAlone(): void
    {
        $root = HtmlParser::parse('<!-- <a|> --><textarea><b|></textarea><i title="<c|>">1 < 2|</i><u|></u|>', true);
        self::assertSame(' <a|> ', $root->children[0]->name);
        self::assertSame('<b|>', $root->children[1]->plain());
        self::assertSame(['title' => '<c|>'], $root->children[2]->attrs);
        self::assertSame('1 < 2|', $root->children[2]->plain());
        self::assertSame('u|', $root->children[3]->name);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unread(): iterable
    {
        yield 'open double quote' => ['<img src=x alt="unfinished <a|>text'];
        yield 'open single quote' => ["<img src=x alt='unfinished <a|>text"];
        yield 'open quote with the other quote in it' => ["<img alt=\"it's <a|>text"];
        yield 'open quote after a space' => ['<img alt = "unfinished <a|>text'];
        yield 'open quote after a name to hide' => ['<b c|="d <a|>text'];
        yield 'open quote in an end tag' => ['<b>x</b c="d <a|'];
        yield 'open quote in a raw text element' => ['<textarea c="d <a|>text'];
        yield 'open quote after a value' => ['<i a="x"b="<a|>text'];
        yield 'open tag after an equals sign' => ['<i a= <a|'];
        yield 'open tag after an unquoted value' => ['<i a=b <a|'];
        yield 'open tag after a slash' => ['<i <a|/'];
        yield 'open tag after a closed quote' => ['<i a="<a|>"'];
        yield 'instruction' => ["<?x <p| a='<a|>' b|>y"];
        yield 'quote in an end tag' => ['<b>x</b c="y>z" d|=\'>\' e|>'];
        yield 'quote in the end tag of a raw text element' => ['<textarea></textarea a="<b c=\'>\' d|>">x'];
    }

    #[DataProvider('unread')]
    public function testWritesNoPlaceholder(string $html): void
    {
        foreach ([$html, '<u|>y</u|>' . $html] as $input) {
            $tree = print_r(HtmlParser::parse($input, true), true);
            self::assertStringNotContainsString('carve-name-', $tree);
        }
    }

    public function testKeepsTheTextOfAnOpenQuote(): void
    {
        $image = HtmlParser::parse('<img src=x alt="unfinished <a|>text', true)->children[0];
        self::assertSame(['src' => 'x', 'alt' => 'unfinished <a|>text'], $image->attrs);
    }

    public function testDropsTheAttributesOfAnEndTag(): void
    {
        $root = HtmlParser::parse('<b|>x</b| c="y>z">', true);
        self::assertCount(1, $root->children);
        self::assertSame('x', $root->plain());
    }

    public function testReportsWhatIsLost(): void
    {
        $result = Carve::importDocument("<a|\nSee </#fig-x-a>.\nx", ...Opts::import(['from' => 'html']));
        self::assertSame("[.\nx]{see}\n", $result->source);
        self::assertSame(
            ['import-attribute-dropped', 'import-attribute-dropped', 'import-element-mapped'],
            array_map(static fn ($d): string => $d->code->value, $result->diagnostics),
        );
    }
}
