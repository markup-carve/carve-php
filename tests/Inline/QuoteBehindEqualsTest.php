<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\ProseMirror\EditorQuotes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * C2-I-104: a quote behind `=` opens before punctuation, and one behind `:` closes before it.
 */
final class QuoteBehindEqualsTest extends TestCase
{
    /**
     * @return iterable<array{string, string}>
     */
    public static function quotes(): iterable
    {
        // CC-9655 and CC-9656.
        yield ['path="./data", ext=".crv" and sep=",".', '<p>path=“./data”, ext=“.crv” and sep=“,”.</p>'];
        yield ['"a=" b, "c="', '<p>“a=” b, “c=”</p>'];

        yield ['selector=":hover" href="../x"', '<p>selector=“:hover” href=“../x”</p>'];
        yield ["a='.b' c='?' d='90s'", '<p>a=‘.b’ c=‘?’ d=’90s’</p>'];

        foreach (['.', ',', ';', ':', '!', '?', ')', ']'] as $mark) {
            yield ['a="' . $mark . 'x', '<p>a=“' . $mark . 'x</p>'];
            yield ['a:"' . $mark . 'x', '<p>a:”' . $mark . 'x</p>'];
        }

        yield ['a="\\.b" c="{%n%}.d" e="... f', '<p>a=“.b” c=“.d” e=“… f</p>'];
        yield ['*a="* [b="](/u) c="\\ d="' . "\n" . 'e', "<p><strong>a=”</strong> <a href=\"/u\">b=”</a> c=”&nbsp;d=”\ne</p>"];
    }

    #[DataProvider('quotes')]
    public function testEveryReaderAgrees(string $source, string $html): void
    {
        self::assertSame($html, Carve::render($source . "\n"));
        self::assertSame($html, Carve::render(Carve::format($source . "\n")));

        $written = Carve::writeWithDiagnostics(Carve::parse($source . "\n"));
        self::assertSame([], $written->diagnostics);
        self::assertSame($html, Carve::render($written->source));

        $typed = json_encode(self::typed(json_decode(Carve::encodeTree(Carve::parse($source . "\n")))));
        self::assertSame($html, Carve::render(Carve::smartTypographyTree(Carve::decodeTree((string)$typed))));
    }

    public function testEditorQuotes(): void
    {
        $quote = ['type' => 'smart_punctuation', 'kind' => 'right_double_quote', 'glyph' => '”', 'source' => '"'];
        foreach (['=' => 'left_double_quote', ':' => 'right_double_quote'] as $sign => $kind) {
            $nodes = [['type' => 'text', 'value' => 'a' . $sign], $quote, ['type' => 'text', 'value' => './b']];
            (new EditorQuotes())->turn($nodes);

            self::assertSame($kind, $nodes[1]['kind'] ?? null);
        }
    }

    /**
     * A closing glyph that the source typed is not respelled as a straight quote that opens.
     */
    public function testAnImportKeepsTheGlyphs(): void
    {
        foreach (['“a=”.', 'a=”./b', 'a=“./b”', 'a:”.', 'a:“.'] as $text) {
            foreach ([ImportFormat::Html, ImportFormat::Gfm] as $format) {
                $result = Carve::importDocument($text, host: new PhpImport(from: $format));

                self::assertSame('<p>' . $text . '</p>', Carve::render($result->source));
            }
        }
    }

    public function testGeneratedDocumentsKeepTheirHtml(): void
    {
        $random = new Randomizer(new Mt19937(8989));
        $parts = explode('|', '="|=\'|:"|:\'|"|\'|=|:|.|,|;|!|?|)|(|]|[|a|b1|9| |\\ |*|/|`c`|...|--|{%n%}|\"|\.|“|”|$x|[f](/v)|!=|{=|=}');
        array_push($parts, "\n", "\\\n", ' %% c', '| ');
        for ($run = 0; $run < 1000; $run++) {
            $source = 'k';
            for ($i = $random->getInt(3, 12); $i > 0; $i--) {
                $source .= $parts[$random->getInt(0, $random->getInt(0, 1) === 0 ? 3 : count($parts) - 1)];
            }
            $source .= "\n";
            $html = Carve::render($source);

            self::assertSame($html, Carve::render(Carve::format($source)), 'fmt ' . json_encode($source));
            self::assertSame($html, Carve::render(Carve::write(Carve::parse($source))), 'write ' . json_encode($source));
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
