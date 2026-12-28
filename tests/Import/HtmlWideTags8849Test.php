<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use Dom\HTMLDocument;
use MarkupCarve\Carve\Import\HtmlParser;
use MarkupCarve\Carve\Import\WideTags;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;

/**
 * carve#8849: many attributes on one tag cost quadratic time in PHP's HTML parser and in the walk over them.
 */
#[RequiresPhp('>= 8.4.0')]
final class HtmlWideTags8849Test extends TestCase
{
    public function testManyAttributesAreReadInOrder(): void
    {
        // Compared one by one, these take about half a minute.
        $count = 40_000;
        $div = HtmlParser::parse('<div ' . self::attributes($count) . '>x</div>')->children[0];

        $this->assertCount($count, $div->attrs);
        $this->assertSame('a' . ($count - 1), array_key_last($div->attrs));
        $this->assertSame('x', $div->plain());

        // No tag has many attributes here, however the search for one starts.
        foreach (['<p', '<a', '<p a=1>'] as $start) {
            $this->assertNull((new WideTags(str_repeat($start, $count) . '>'))->html);
        }
    }

    /**
     * @param string $html
     * @param bool $shortened Whether the short form can stand for the input.
     */
    #[DataProvider('inputs')]
    public function testATagIsReadAsPhpReadsIt(string $html, bool $shortened): void
    {
        $body = HTMLDocument::createEmpty()->createElement('body');
        $body->innerHTML = $html;
        $expected = [];
        foreach ($body->querySelectorAll('*') as $element) {
            $expected[] = [strtolower($element->localName), HtmlParser::attributes($element)];
        }
        $actual = [];
        $pending = array_reverse(HtmlParser::parse($html)->children);
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node->isElement()) {
                $actual[] = [strtolower($node->name), $node->attrs];
            }
            array_push($pending, ...array_reverse($node->children));
        }
        $wide = new WideTags($html);

        $this->assertSame($expected, $actual);
        $this->assertSame($shortened, $wide->html !== null && $wide->restore(HtmlParser::parse($wide->html)));
    }

    /**
     * The parser reads the encoding of a document from its first 1024 bytes.
     */
    #[DataProvider('documents')]
    public function testADocumentKeepsItsEncoding(string $html, string $title, string $text): void
    {
        $root = HtmlParser::parse($html);
        $titles = [];
        $pending = $root->children;
        while ($pending !== []) {
            $node = array_pop($pending);
            $titles[] = $node->attrs['title'] ?? '';
            array_push($pending, ...$node->children);
        }

        $this->assertContains($title, $titles);
        $this->assertStringContainsString($text, $root->plain());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function documents(): array
    {
        $many = self::attributes(150);
        $escaped = "\x1b\x24B\x24\x22\x1b(B";
        $japanese = '<meta charset=iso-2022-jp>';

        return [
            'UTF-8' => ["<!doctype html><p $many title=é>é", 'é', 'é'],
            'ASCII' => ["<!doctype html><meta charset=latin1><p $many title=e>e", 'e', 'e'],
            'Latin 1' => ["<!doctype html><meta charset=latin1><p $many title=\xe9>\xe9", 'é', 'é'],
            'ISO-2022-JP' => ["<!doctype html>$japanese<p $many title='$escaped'>$escaped", 'あ', 'あ'],
            'shift characters' => ["<!doctype html>$japanese<p $many title='a\x0eb'>t", "a\u{fffd}b", 't'],
            'a declaration that is too late' => ["<!doctype html><p $many title='$escaped'>$japanese$escaped", $escaped, $escaped],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function inputs(): array
    {
        $many = self::attributes(150);
        $select = '<select><button><selectedcontent></selectedcontent></button>';

        return [
            'names again in a later part' => ["<p $many A3=x a140=y b=1 B=2>t<i>u</i></p>", true],
            'all forms of a value' => ["<p $many b c = \"x > y\"d='<p>' e=f/ /g = =h &amp;=&lt; i=\"&quot;\" />t", true],
            'no space between two parts' => ['<p ' . str_repeat("x=''", 64) . "b=''c>t</p>", true],
            'two tags' => ["<p $many>a</p><section\n$many c>b</section>", true],
            'few attributes' => ['<p ' . self::attributes(64) . '>t</p>', false],
            'a comment' => ["<!-- <p $many> --><p>t</p>", false],
            'raw text' => ["<textarea><p $many></textarea><p>t</p>", false],
            'a value' => ["<p title='<p $many>'>t</p>", false],
            'a quote that a comment leaves open' => ["<!-- <p b=\"--><p c=\"1\" $many>t</p>", false],
            'a tag that is dropped' => ["<tr $many><p>t</p>", false],
            'SVG' => ["<svg $many viewbox=1><g/></svg>", false],
            'a tag without an end' => ["<p>t</p><p $many", false],
            'a quote without its end' => ["<p>q</p><p $many title=\"x >t</p><p>u</p>", false],
            'such a quote behind a value' => ['<p ' . self::attributes(64) . " x=''title=\"x >t</p><p>u</p>", false],
            'a value without a text' => ["<p $many title=>t</p>", true],
            'an option' => ["$select<option>a<option $many selected>b</select>", false],
            'a copy next to a lost tag' => ["$select<option selected><span $many>a</span></select><textarea><p $many>", false],
            'the mark itself' => ["<p carve-wide-tag=0 $many>t</p>", true],
        ];
    }

    private static function attributes(int $count): string
    {
        return implode(' ', array_map(static fn (int $at): string => "a$at=$at", range(0, $count - 1)));
    }
}
