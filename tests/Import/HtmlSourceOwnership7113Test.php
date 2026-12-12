<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Import\HtmlParser;
use MarkupCarve\Carve\Import\SourceLocations;
use MarkupCarve\Carve\Import\SourceMarks;
use MarkupCarve\Carve\Import\SourceTokenScan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HtmlSourceOwnership7113Test extends TestCase
{
    protected function setUp(): void
    {
        if (!HtmlParser::html5()) {
            self::markTestSkipped('These ranges use the HTML5 parser');
        }
    }

    /**
     * @return iterable<string, array{string, string, string, int, int}>
     */
    public static function ranges(): iterable
    {
        yield 'head whitespace' => ['<head>&#32;x', 'import-whitespace-normalized', '#text', 6, 12];

        yield 'fostered text precedes late html tag' => [
            '<!doctype html><table><tr><td>x</td></tr>y</table><html id=x>',
            'import-attribute-dropped', 'html', 15, 61,
        ];

        yield 'bogus processing instruction' => ['<head><?pi>w', 'import-element-dropped', '#comment', 6, 11];
        yield 'bogus declaration' => ['<head><!x>w', 'import-element-dropped', '#comment', 6, 10];
        yield 'unterminated comment' => ['<!-- x > y', 'import-element-dropped', '#comment', 0, 10];
        yield 'malformed closed comment' => ['<!--x--!><p onclick=x>ok</p>', 'import-attribute-dropped', 'p', 9, 28];
        yield 'empty comment opener' => ['<!--><p onclick=x>ok</p>', 'import-attribute-dropped', 'p', 5, 24];
        yield 'table pops select' => ['<!DOCTYPE html><table><select onclick=x></table>', 'import-element-dropped', 'select', 22, 40];
        yield 'table pops svg' => ['<!DOCTYPE html><table><svg><title onclick=x></table>', 'import-element-dropped', 'svg', 22, 44];
        yield 'foreign breakout' => ['<svg><head onclick=x>abc', 'import-element-dropped', 'svg', 0, 5];
        yield 'paragraph closed by block' => ['<p><div onclick=x>x</p>y</div>', 'import-attribute-dropped', 'div', 3, 30];
        yield 'block ignored inside select' => [
            '<p onclick=x><select><div>ignored</div></select>tail</p>', 'import-attribute-dropped', 'p', 0, 56,
        ];

        yield 'paragraph closes inline descendants' => [
            '<p><span><div onclick=x>1</span>2</div>', 'import-attribute-dropped', 'div', 9, 39,
        ];

        yield 'adoption agency preserves block owner' => [
            '<a onclick=x><div onclick=y>x</a>y</div>', 'import-attribute-dropped', 'div', 13, 40,
        ];

        yield 'adoption agency preserves block owner with bold' => [
            '<b onclick=x><div onclick=y>x</b>y</div>', 'import-attribute-dropped', 'div', 13, 40,
        ];

        yield 'formatting closer leaves paragraph open' => [
            '<b><p onclick=x>x</b>y</p>', 'import-attribute-dropped', 'p', 3, 26,
        ];

        yield 'figure closes paragraph' => [
            '<p><figure onclick=x>x</p>y</figure>', 'import-attribute-dropped', 'figure', 3, 36,
        ];

        yield 'body closer keeps child' => ['<body><div onclick=x>x</body>y', 'import-attribute-dropped', 'div', 6, 30];
        yield 'body closer ends body' => [
            '<!DOCTYPE html><html><body onclick=x>Hi</body></html>', 'import-attribute-dropped', 'body', 21, 46,
        ];

        yield 'body closer before document comment' => [
            '<html><body onclick=x>x</body></html><!--c-->', 'import-attribute-dropped', 'body', 6, 30,
        ];

        yield 'body closer before EOF comment' => [
            '<html><body onclick=x>x</body></html><!-- unterminated', 'import-attribute-dropped', 'body', 6, 30,
        ];

        yield 'body closer before ignored doctype' => [
            '<html><body onclick=x>x</body><!doctype x></html>', 'import-attribute-dropped', 'body', 6, 30,
        ];

        yield 'body closer before bogus processing instruction' => [
            '<html><body onclick=b>x</body></html><?pi>', 'import-attribute-dropped', 'body', 6, 30,
        ];

        yield 'body closer before bogus declaration' => [
            '<html><body onclick=b>x</body></html><!x>', 'import-attribute-dropped', 'body', 6, 30,
        ];

        yield 'body closer before unmatched end tag' => [
            '<!doctype html><html><body onclick=x>x</body></div></html>', 'import-attribute-dropped', 'body', 21, 45,
        ];

        yield 'body closer before ignored end tag attributes' => [
            '<html><body onclick=x>x</body></div id=x></html>', 'import-attribute-dropped', 'body', 6, 30,
        ];

        yield 'body closer before long ignored tail' => [
            '<html><body onclick=x>x</body>' . str_repeat('</div>', 10000) . '</html>',
            'import-attribute-dropped', 'body', 6, 30,
        ];

        yield 'ignored table section cannot close live descendant' => [
            '<tbody onclick=x><span onclick=x>x</tbody><div onclick=z>end</div>',
            'import-attribute-dropped', 'span', 17, 66,
        ];

        yield 'ignored head closer cannot close body descendant' => [
            '<head><div onclick=x>hello</head>world</div>',
            'import-attribute-dropped', 'div', 6, 44,
        ];

        yield 'block inside button does not close outer paragraph' => [
            '<p onclick=x><button><div onclick=y>x</div></button>tail</p>',
            'import-attribute-dropped', 'p', 0, 60,
        ];

        yield 'body closer before child end tag' => [
            '<!doctype html><html><body onclick=x><div>x</body></div></html>',
            'import-attribute-dropped', 'body', 21, 50,
        ];

        yield 'duplicate body closer follows reference importer' => [
            '<html><body onclick=x>x</body></body></html>', 'import-attribute-dropped', 'body', 6, 37,
        ];

        yield 'html closer bounds unclosed body' => [
            '<html><body onclick=x>x</html>', 'import-attribute-dropped', 'body', 6, 23,
        ];

        yield 'document closer bounds text' => [
            '<html><body> &amp; </body></html>', 'import-whitespace-normalized', '#text', 12, 19,
        ];

        yield 'foreign font breakout' => [
            '<svg><font color=red><script><p onclick=x></script></font></svg><p onclick=y>ok</p>',
            'import-attribute-dropped', 'p', 64, 83,
        ];

        yield 'self-closing foreign tags do not hold integration context' => [
            '<svg><g/><foreignObject/><script><p onclick=a>x</script></svg><p onclick=b>ok</p>',
            'import-attribute-dropped', 'p', 33, 62,
        ];

        yield 'HTML self-closing flag does not close div' => [
            '<div onclick=x />y</div>', 'import-attribute-dropped', 'div', 0, 24,
        ];

        yield 'MathML annotation without HTML encoding breaks out' => [
            '<math onclick=m><annotation-xml><p onclick=x>X</annotation-xml></math><p onclick=y>Y</p>',
            'import-attribute-dropped', 'p', 32, 70,
        ];

        yield 'MathML annotation plain encoding breaks out' => [
            '<math onclick=m><annotation-xml encoding="text/plain"><div onclick=x>X</annotation-xml></math><div onclick=y>Y</div>',
            'import-attribute-dropped', 'div', 54, 116,
        ];

        yield 'MathML annotation HTML encoding keeps foreign parent' => [
            '<math onclick=m><annotation-xml encoding="text/html"><p onclick=x>X</p></annotation-xml></math><p onclick=y>Y</p>',
            'import-attribute-dropped', 'p', 95, 113,
        ];

        yield 'MathML annotation decodes numeric encoding reference' => [
            '<math><annotation-xml encoding="text&#47;html"><p onclick=x>x</p></annotation-xml></math>',
            'import-element-mapped', 'math', 0, 89,
        ];

        yield 'MathML annotation decodes semicolonless numeric reference' => [
            '<math onclick=m><annotation-xml encoding="text&#47html"><div onclick=x>X</div></annotation-xml></math>',
            'import-attribute-dropped', 'math', 0, 102,
        ];

        yield 'MathML annotation decodes named encoding reference' => [
            '<math><annotation-xml encoding="text&sol;html"><p onclick=x>x</p></annotation-xml></math>',
            'import-element-mapped', 'math', 0, 89,
        ];

        yield 'MathML annotation uses first encoding attribute' => [
            '<math><annotation-xml encoding=text/plain encoding=text/html><p onclick=x>X</annotation-xml></math><p onclick=y>Y</p>',
            'import-attribute-dropped', 'p', 61, 99,
        ];

        yield 'MathML annotation ignores encoding text in another attribute' => [
            '<math><annotation-xml data-x=" encoding=text/html" encoding=text/plain><p onclick=x>X'
                . '</annotation-xml></math><p onclick=y>Y</p>',
            'import-attribute-dropped', 'p', 71, 109,
        ];

        yield 'foreign non-breakout' => ['<svg><section>x</section></svg>', 'import-element-dropped', 'svg', 0, 31];
        yield 'foreign CDATA holds fake tags' => [
            '<svg><![CDATA[x> <p> ]]></svg><p onclick=y>z</p>', 'import-attribute-dropped', 'p', 30, 48,
        ];

        yield 'foreign CDATA holds fake closers' => [
            '<math>x<![CDATA[x> <p> ]]>y</svg><p onclick=y>z</p>', 'import-attribute-dropped', 'p', 33, 51,
        ];

        yield 'unmatched foreign closer bounds CDATA text' => [
            '<math><![CDATA[x> <p> ]]></svg><p onclick=z>z</p>', 'import-whitespace-normalized', '#text', 6, 25,
        ];

        yield 'unmatched foreign closer releases SVG owner' => [
            '<svg onclick=x><g onclick=y>t</foo><p onclick=z>q</p>', 'import-attribute-dropped', 'p', 35, 53,
        ];

        yield 'unmatched foreign closer does not close SVG owner' => [
            '<svg onclick=x><g>t</foo><circle/></svg>', 'import-element-dropped', 'svg', 0, 40,
        ];

        yield 'nested foreign breakout preserves raw script' => [
            '<svg><math><div>x</div><script><p onclick=fake></script><p onclick=real>real</p>',
            'import-attribute-dropped', 'p', 56, 80,
        ];

        yield 'SVG mi is not a MathML integration point' => [
            '<svg><mi><div>x</div><script><p onclick=fake></script><p onclick=real>real</p>',
            'import-attribute-dropped', 'p', 54, 78,
        ];

        yield 'ignored table closer in template' => [
            '<!DOCTYPE html><table><template onclick=x></table>', 'import-structure-repaired', 'template', 22, 50,
        ];

        yield 'whitespace after comment' => ['<head><!--c--> x', 'import-whitespace-normalized', '#text', 14, 16];

        yield 'raw script closes after unclosed comment text' => [
            '<script><!-- x </script><p onclick=x>ok</p>', 'import-attribute-dropped', 'p', 24, 43,
        ];

        yield 'raw style closes after unclosed comment text' => [
            '<style><!-- x </style><p onclick=x>ok</p>', 'import-attribute-dropped', 'p', 22, 41,
        ];

        yield 'raw textarea closes after unclosed comment text' => [
            '<textarea><!-- x </textarea><p onclick=x>ok</p>', 'import-attribute-dropped', 'p', 28, 47,
        ];

        yield 'raw comment in table leaves fostered text visible' => [
            '<table><script><!-- x </script> foo </table>', 'import-whitespace-normalized', '#text', 31, 36,
        ];

        yield 'raw style in table leaves fostered text visible' => [
            '<table><style><!-- x </style> foo </table>', 'import-whitespace-normalized', '#text', 29, 34,
        ];

        yield 'whitespace after slash does not close raw script' => [
            '<script>foo</ script><p onclick=x>fake</p></script><p onclick=y>real</p>',
            'import-attribute-dropped', 'p', 51, 72,
        ];
    }

    #[DataProvider('ranges')]
    public function testDiagnosticUsesItsActualSource(string $html, string $code, string $foreignType, int $start, int $end): void
    {
        $entries = array_values(array_filter(
            HtmlImporter::import($html)->diagnostics,
            static fn ($entry): bool => $entry->code->value === $code && $entry->foreignType === $foreignType,
        ));
        self::assertNotEmpty($entries, $html);
        self::assertSame([$start, $end], [$entries[0]->range?->startOffset, $entries[0]->range?->endOffset], $html);
    }

    public function testIgnoredHeadTokenDoesNotClaimImpliedHead(): void
    {
        foreach (['<!DOCTYPE html><table><head>', '<!DOCTYPE html><table><tbody><head>'] as $html) {
            $types = array_map(static fn ($entry): ?string => $entry->foreignType, HtmlImporter::import($html)->diagnostics);
            self::assertNotContains('head', $types, $html);
        }
    }

    public function testHtmlIntegrationPointKeepsForeignParentOpen(): void
    {
        $html = '<svg><foreignObject><p onclick=x>abc</p></foreignObject></svg>';
        $entries = array_values(array_filter(
            HtmlImporter::import($html)->diagnostics,
            static fn ($entry): bool => $entry->foreignType === 'svg',
        ));
        self::assertNotEmpty($entries);
        self::assertSame([0, strlen($html)], [$entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testRawTextWithinIntegrationPointDoesNotExposeTags(): void
    {
        $html = '<svg><foreignObject><script><p></script></foreignObject></svg><p onclick=x>ok</p>';
        $entries = array_values(array_filter(
            HtmlImporter::import($html)->diagnostics,
            static fn ($entry): bool => $entry->foreignType === 'p',
        ));
        self::assertCount(1, $entries);
        self::assertSame([62, 81], [$entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testMathTextIntegrationPointKeepsMathOpen(): void
    {
        $html = '<math><mi><p>x</p></mi></math>';
        $entries = array_values(array_filter(
            HtmlImporter::import($html)->diagnostics,
            static fn ($entry): bool => $entry->foreignType === 'math',
        ));
        self::assertNotEmpty($entries);
        self::assertSame([0, strlen($html)], [$entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testParagraphStaysOpenAroundHtmlIntegrationPoint(): void
    {
        $html = '<p onclick=x><svg><foreignObject><div>x</div></foreignObject></svg>z</p>';
        $entries = array_values(array_filter(
            HtmlImporter::import($html)->diagnostics,
            static fn ($entry): bool => $entry->foreignType === 'p',
        ));
        self::assertNotEmpty($entries);
        self::assertSame([0, strlen($html)], [$entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    public function testAnchorCloneKeepsSourceAfterParagraphCloser(): void
    {
        $entries = array_values(array_filter(
            HtmlImporter::import('<p><a onclick=x>x</p>y</a>')->diagnostics,
            static fn ($entry): bool => $entry->foreignType === 'a',
        ));
        self::assertCount(2, $entries);
        self::assertSame([3, 17], [$entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
        self::assertSame([3, 26], [$entries[1]->range?->startOffset, $entries[1]->range?->endOffset]);
    }

    public function testAnchorCloneKeepsSourceAfterListCloser(): void
    {
        $entries = array_values(array_filter(
            HtmlImporter::import('<ul><a onclick=x><div>x</ul>y')->diagnostics,
            static fn ($entry): bool => $entry->foreignType === 'a',
        ));
        self::assertCount(3, $entries);
        self::assertSame([4, 23], [$entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
        self::assertSame([4, 29], [$entries[1]->range?->startOffset, $entries[1]->range?->endOffset]);
    }

    public function testDocumentCloserKeepsUnclosedChildRange(): void
    {
        $entries = array_values(array_filter(
            HtmlImporter::import('<html><body onclick=x><p onclick=y>x</body></html>')->diagnostics,
            static fn ($entry): bool => $entry->code->value === 'import-attribute-dropped',
        ));
        self::assertSame(
            [['body', 6, 43], ['p', 22, 50]],
            array_map(static fn ($entry): array => [$entry->foreignType, $entry->range?->startOffset, $entry->range?->endOffset], $entries),
        );
    }

    public function testForeignCdataDoesNotClaimFollowingComment(): void
    {
        $html = '<svg><![CDATA[x]]></svg><!--real-->';
        $entries = array_values(array_filter(
            HtmlImporter::import($html)->diagnostics,
            static fn ($entry): bool => in_array($entry->foreignType, ['svg', '#comment'], true),
        ));
        self::assertSame(
            [['svg', 0, 24], ['#comment', 24, 35]],
            array_map(static fn ($entry): array => [$entry->foreignType, $entry->range?->startOffset, $entry->range?->endOffset], $entries),
        );
    }

    public function testForeignTableNameKeepsItsOwnSourceToken(): void
    {
        $html = '<svg><td>x</td></svg><table><tr><td onclick=y></td></tr></table>';
        $root = HtmlParser::parse($html);
        SourceLocations::assign($html, $root);

        $foreignCell = $root->children[0]->children[0];
        $tableCell = $root->children[1]->children[0]->children[0]->children[0];
        self::assertSame([5, 15], [$foreignCell->sourceStart, $foreignCell->sourceEnd]);
        self::assertSame([32, 51], [$tableCell->sourceStart, $tableCell->sourceEnd]);
    }

    public function testForeignHtmlVoidNameKeepsItsClosingTag(): void
    {
        $html = '<svg><area onclick=x><circle onclick=y></circle></area></svg>';
        $root = HtmlParser::parse($html);
        SourceLocations::assign($html, $root);

        $area = $root->children[0]->children[0];
        self::assertSame([5, 55], [$area->sourceStart, $area->sourceEnd]);
    }

    public function testFosterParentedElementsKeepTheirSourceTokens(): void
    {
        $html = '<svg><style><table><style data-i=a></style><select><style data-i=b></style></select></table>';
        $entries = array_values(array_filter(
            HtmlImporter::import($html)->diagnostics,
            static fn ($entry): bool => $entry->foreignType === 'style',
        ));
        self::assertCount(1, $entries);
        self::assertSame([19, 43], [$entries[0]->range?->startOffset, $entries[0]->range?->endOffset]);
    }

    /**
     * @return iterable<string, array{string, array<array{string, int, int}>}>
     */
    public static function fosteredSiblings(): iterable
    {
        yield 'same tag in the fostered element and a cell' => [
            '<table><tr><td><b onclick=a>x</b></td></tr><p onclick=p><b onclick=b>y</b></p></table>',
            [['p', 43, 78], ['b', 56, 74], ['b', 15, 33]],
        ];

        yield 'same tag as the fostered element' => [
            '<table><tr><td><p onclick=a>x</p></td></tr><p onclick=b>y</p></table>',
            [['p', 43, 61], ['p', 15, 33]],
        ];

        yield 'earlier element outside the table' => [
            '<b onclick=q>q</b><table><tr><td><b onclick=a>x</b></td></tr><p><b onclick=b>y</b></p></table>',
            [['b', 0, 18], ['b', 64, 82], ['b', 33, 51]],
        ];

        yield 'row tag pops an open fostered element' => [
            '<table><section onclick=a>x<tr><td onclick=b>y</td></tr></table>',
            [['section', 7, 27], ['td', 31, 51]],
        ];

        yield 'clone starts at the tag of its original' => [
            '<table><tr><i onclick=a>x<td>n</td></tr></table><p>y</p>',
            [['i', 11, 25], ['i', 11, 52]],
        ];

        yield 'table tag closes the open table' => [
            '<table onclick=a><table onclick=b><tr onclick=c><td>x</td></tr></table><button onclick=d>y<th>z</button>',
            [['table', 0, 17], ['table', 17, 71], ['tr', 34, 63], ['button', 71, 104]],
        ];

        yield 'implied and explicit table bodies' => [
            '<table><tr><td><table><tbody onclick=a><tr><td>n</td></tr></tbody></table></td></tr></table>',
            [['tbody', 22, 66]],
        ];

        yield 'mixed-case SVG name beside a fostered element' => [
            '<svg><foreignObject><table><tr><td>x</td></tr><b onclick=a>y</b></table></foreignObject></svg>'
                . '<p onclick=b>z</p>',
            [['p', 94, 112]],
        ];

        yield 'tag the parser renames beside a fostered element' => [
            '<table><tr><td><image onclick=a src=b></td></tr><p>y</p></table>',
            [['img', 15, 38]],
        ];

        yield 'tag name with an underscore' => [
            '<table><my_tag onclick=a>x</my_tag></table>',
            [['my_tag', 7, 35]],
        ];

        yield 'a table hides an outer element from its end tag' => [
            '<div><table></div><tbody onclick=x><tr><td>y</td></tr></tbody></table>',
            [['tbody', 18, 62]],
        ];

        yield 'a paragraph end tag leaves foreign content' => [
            '<math></p><script><form onclick=fake></script><form onclick=real>',
            [['form', 46, 65]],
        ];

        yield 'a template end tag closes over a table' => [
            '<h2 onclick=a><template><table onclick=b></template>x</h2>',
            [['h2', 0, 58]],
        ];

        yield 'an anchor ends the open anchor' => [
            '<table><tr><td><a onclick=a>x<a onclick=b>y</a>z</a></td></tr></table>',
            [['a', 15, 29], ['a', 29, 47]],
        ];

        yield 'a block hides a span from its end tag' => [
            '<span onclick=a><div>x</span>y</div></span>',
            [['span', 0, 43]],
        ];

        yield 'quirks mode keeps a table in its paragraph' => [
            '<html><body><p onclick=a><table><tr><td><div onclick=b>x</div></td></tr></table></p>',
            [['p', 12, 84], ['div', 40, 62]],
        ];
    }

    /**
     * @param string $html
     * @param array<array{string, int, int}> $expected
     */
    #[DataProvider('fosteredSiblings')]
    public function testEachNodeKeepsTheRangeOfItsOwnTag(string $html, array $expected): void
    {
        $actual = [];
        foreach (HtmlImporter::import($html)->diagnostics as $entry) {
            if ($entry->code->value === 'import-attribute-dropped') {
                $actual[] = [$entry->foreignType, $entry->range?->startOffset, $entry->range?->endOffset];
            }
        }
        self::assertSame($expected, $actual, $html);
    }

    public function testHtmlContentInSvgHidesTheSvgFromItsEndTag(): void
    {
        $html = '<svg><desc><p>x</svg>y</p></desc></svg>';
        $root = HtmlParser::parse($html);
        SourceLocations::assign($html, $root);

        self::assertSame([0, 39], [$root->children[0]->sourceStart, $root->children[0]->sourceEnd]);
    }

    public function testOftenUsedFormattingTagIsPairedInItsContainer(): void
    {
        $html = '<table><tr><td><b onclick=a>1</b><b onclick=b>2</b></td></tr><p><b onclick=c>3</b></p><b onclick=d>4</b></table>';
        $found = [];
        foreach (HtmlImporter::import($html)->diagnostics as $entry) {
            if ($entry->foreignType === 'b') {
                $found[] = substr($html, (int)$entry->range?->startOffset, 13);
            }
        }
        self::assertSame(['<b onclick=c>', '<b onclick=d>', '<b onclick=a>', '<b onclick=b>'], $found);
    }

    public function testManyOpenFormattingElementsKeepTheParserLimit(): void
    {
        // The parser reopens three equal elements per table; marks that told them apart would make it reopen all.
        $html = str_repeat('<table><b>', 400);
        $tokens = (new SourceTokenScan())->scan($html);
        $marks = SourceMarks::read($html, HtmlParser::parse($html), $tokens);

        self::assertNotNull($marks);
    }

    public function testFosteredCommentKeepsItsSourceBesideNul(): void
    {
        $html = "<table><!--a--><tr><td><!--b--></td></tr><p>\0<!--c--></p></table>";
        $starts = [];
        foreach (HtmlImporter::import($html)->diagnostics as $entry) {
            if ($entry->foreignType === '#comment') {
                $starts[] = $entry->range?->startOffset;
            }
        }
        self::assertSame([45, 23], $starts);
    }
}
