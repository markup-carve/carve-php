<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\ProseMirror\EditorQuotes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * markup-carve/carve#8728, C2-I-104: a quote behind `:` or `=` closes when nothing it could open follows it.
 */
final class QuoteBehindColon8728Test extends TestCase
{
    /**
     * @return iterable<array{string, string}>
     */
    public static function quotes(): iterable
    {
        yield ['"Note:" before', '<p>“Note:” before</p>'];
        yield ['"Note:", he said', '<p>“Note:”, he said</p>'];
        yield ['("Tip:")', '<p>(“Tip:”)</p>'];
        yield ['key:"value" and a="b"', '<p>key:“value” and a=“b”</p>'];
        yield ['key:"*value*"', '<p>key:“<strong>value</strong>”</p>'];
        yield ['key:"`code`"', '<p>key:“<code>code</code>”</p>'];
        yield ["'He said \"Note:\"'", '<p>‘He said “Note:“‘</p>'];
        yield ["Write \"Note:\" before it, or 'Tip:' instead.", '<p>Write “Note:” before it, or ‘Tip:’ instead.</p>'];
        yield [
            "*\"a:\"* [\"b=\"](/u) \"c:\"{%n%} \"d=\"\\ e:\"[f](/v)\" \"g:\"\\\n\"h=\"",
            '<p><strong>“a:”</strong> <a href="/u">“b=”</a> “c:” “d=”&nbsp;'
                . "e:“<a href=\"/v\">f</a>” “g:”<br>\n“h=”</p>",
        ];

        yield ['a:"\\, b:"\\* c:"... d:"--', '<p>a:”, b:“* c:”… d:“–</p>'];
        yield ["a:\"\nb=\"{%n%}, c:\"{%n%}{%m%}d", "<p>a:”\nb=”, c:“d</p>"];
        yield ["\"c:\" %% x\nd='e=' %% y", "<p>“c:”\nd=‘e=’</p>"];
        yield ["j:'90s k:'t l:'", '<p>j:’90s k:‘t l:’</p>'];
        yield ['{+"a:"+} {="b:"=} /"c:"/', '<p><ins>“a:”</ins> <mark>“b:”</mark> <em>“c:”</em></p>'];
    }

    #[DataProvider('quotes')]
    public function testRender(string $source, string $html): void
    {
        self::assertSame($html, Carve::render($source . "\n"));
    }

    #[DataProvider('quotes')]
    public function testWriteReadsBack(string $source, string $html): void
    {
        $written = Carve::writeWithDiagnostics(Carve::parse($source . "\n"));

        self::assertSame([], $written->diagnostics);
        self::assertSame($html, Carve::render($written->source));
    }

    #[DataProvider('quotes')]
    public function testTreeCallReadsQuotesAsTheParserDoes(string $source, string $html): void
    {
        $tree = self::typed(json_decode(Carve::encodeTree(Carve::parse($source . "\n"))));

        self::assertSame($html, Carve::render(Carve::smartTypographyTree(Carve::decodeTree((string)json_encode($tree)))));
    }

    public function testEditorQuotes(): void
    {
        $quote = ['type' => 'smart_punctuation', 'kind' => 'left_double_quote', 'glyph' => '“', 'source' => '"'];
        $colon = ['type' => 'text', 'value' => 'a:'];
        $kinds = [
            'right_double_quote' => [
                [],
                [['type' => 'text', 'value' => ', b']],
                [['type' => 'soft_break']],
                [['type' => 'comment', 'form' => 'line', 'value' => 'c']],
            ],
            'left_double_quote' => [[['type' => 'text', 'value' => 'b']], [['type' => 'code', 'value' => 'b']]],
        ];
        foreach ($kinds as $kind => $tails) {
            foreach ($tails as $tail) {
                $nodes = [$colon, $quote, ...$tail];
                (new EditorQuotes())->turn($nodes);
                self::assertSame($kind, $nodes[1]['kind'] ?? null);
            }
        }
    }

    /**
     * The tree with every quote node typed as text again and without positions.
     */
    private static function typed(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::typed(...), $value);
        }
        if (!is_object($value)) {
            return $value;
        }
        $fields = get_object_vars($value);
        if (($fields['type'] ?? null) === 'smart_punctuation' && in_array($fields['source'] ?? null, ['"', "'"], true)) {
            return ['type' => 'text', 'value' => $fields['source']];
        }
        unset($fields['pos']);

        return (object)array_map(self::typed(...), $fields);
    }
}
