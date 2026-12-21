<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7461, carve#7476, carve#7477: port of carve-js `import/test/authored-destinations-7461.test.ts`.
 */
final class AuthoredDestinations7461Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function imports(): array
    {
        $report = "[guide](/größe) and [w](C:\\dir\\a.txt)\n\n[g]\n\n[g]: /größe\n";
        $query = "[f]\n\n[f]: /?a=1&copy=2 \"x &copy y\"\n";
        $decodesToMark = "[a](/ü) [b](&#99;arveauthoreddestination0)\n";

        return [
            'the report' => [$report, $report],
            'brackets' => ["[a](/x[1].png)\n", "[a](/x[1].png)\n"],
            'references in a link' => ["[guide](/gr&ouml;&szlig;e)\n", "[guide](/größe)\n"],
            'references in an image' => ["![i](/a&quot;b&#92;c \"t\")\n", "![i](/a\"b\\c \"t\")\n"],
            'references in a definition' => ["[g]\n\n[g]: /gr&ouml;&szlig;e\n", "[g]\n\n[g]: /größe\n"],
            'spaces and controls' => ["[a](</ö x&Tab;y&#127;>)\n", "[a](/ö%20x%09y%7F)\n"],
            'a line feed in a definition' => ["[f]\n\n[f]: a&NewLine;b\n", "[f]\n\n[f]: a%0Ab\n"],
            'no-break spaces' => ["[a](/b\u{a0}c&nbsp;d)\n", "[a](/b\u{a0}c\u{a0}d)\n"],
            'a definition on two lines' => ["[g]\n\n[g]:\n  </größe>\n", "[g]\n\n[g]: /größe\n"],
            'a definition in a quote' => ["> [g]\n>\n> [g]: /größe\n", "> [g]\n\n[g]: /größe\n"],
            'a bracket in the label' => ["[g\\]]\n\n[g\\]]: /größe\n", "[g\\]]\n\n[g\\]]: /größe\n"],
            'references without a semicolon' => [$query, $query],
            'an autolink' => ["<https://a.b/[x]ü>\n", "<https://a.b/[x]ü>\n"],
            'an email autolink' => ["<a@b.c>\n", "<a@b.c>\n"],
            'an address without a dot' => ["<a@b>\n", "[a@b](mailto:a@b)\n"],
            'a URL template' => ["<https://a.b/{id}>\n", "[https://a.b\\/{id}](https://a.b/{id})\n"],
            'a decoded space in an autolink' => ["<https://x/a&#32;b>\n", "[https://x/a b](https://x/a%20b)\n"],
            'a destination named like the carve-js mark' => [$decodesToMark, "[a](/ü) [b](carveauthoreddestination0)\n"],
        ];
    }

    #[DataProvider('imports')]
    public function testKeepsAuthoredDestinations(string $input, string $expected): void
    {
        foreach (['markdown', 'gfm'] as $from) {
            $this->assertSame($expected, self::imported($input, $from), $from);
        }
    }

    public function testKeepsAnAngleAutolinkAsALinkWhereCarveHasNoAutolinkForIt(): void
    {
        foreach (['markdown', 'gfm'] as $from) {
            foreach (['{', '}', '|', '^', '`', '\\', '"'] as $char) {
                $href = "https://a.b/[x]ü{$char}c";
                $html = Carve::render(self::imported("<{$href}>\n", $from));
                $attribute = str_replace('"', '&quot;', $href);
                $this->assertSame("<p><a href=\"{$attribute}\">{$href}</a></p>", trim($html), $from . ' ' . $char);
            }
            $html = Carve::render(self::imported("<https://x/\u{85}>\n", $from));
            $this->assertStringContainsString('href="https://x/%C2%85"', $html);
        }
    }

    public function testAssessesAnAngleAutolinkInATableAsNormalized(): void
    {
        $input = "| a |\n|---|\n| [a](/b) <https://a.b/&ouml;> <https://a.b/c> |\n";
        $fidelity = [];
        foreach (Carve::importDocument($input, ...Opts::import(['from' => 'gfm']))->diagnostics as $entry) {
            $fidelity[$entry->code->value][] = $entry->fidelity?->value;
        }
        $this->assertSame(['normalized', 'normalized'], $fidelity['markdown-autolink']);
        $this->assertSame(['preserved'], $fidelity['markdown-link']);
    }

    private static function imported(string $input, string $from): string
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => $from]));
        $losses = preg_grep('/unspellable|refused|denied|dropped/', array_map(
            static fn ($entry) => $entry->code->value,
            $result->diagnostics,
        ));
        self::assertSame([], array_values($losses ?: []), $input);

        return $result->source;
    }
}
