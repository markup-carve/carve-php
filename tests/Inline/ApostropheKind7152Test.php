<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\QuoteGlyphs;
use MarkupCarve\Carve\Extension\SmartQuotes;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7152: the apostrophe is its own smart punctuation kind, `’` in every locale (C2-I-105, C2-X-075). Port of
 * carve-js test/apostrophe-kind-7152.test.ts.
 */
final class ApostropheKind7152Test extends TestCase
{
    /**
     * @return array<string>
     */
    private static function kinds(string $source): array
    {
        $out = [];
        $walk = static function (Node $node) use (&$walk, &$out): void {
            $kind = $node->f['kind'] ?? null;
            if ($node->type === 'smart_punctuation' && ($node->f['source'] ?? null) === "'" && is_string($kind)) {
                $out[] = $kind;
            }
            foreach ($node->children ?? [] as $child) {
                $walk($child);
            }
        };
        $walk(Engine::parse($source));

        return $out;
    }

    private static function localized(string $source, string $locale): string
    {
        return Carve::render($source, ...Opts::render(['extensions' => [SmartQuotes::bundle($locale)], 'smartTypography' => true]));
    }

    public function testKindBetweenWordCharactersAndBeforeADigitOnly(): void
    {
        $this->assertSame(
            ['apostrophe', 'left_single_quote', 'right_single_quote', 'apostrophe', 'apostrophe', 'apostrophe'],
            self::kinds("It's 'q' '90s x{%c%}'s é'1\n"),
        );
        // A mark, an atom and a bracket are no neighbors (C2-I-104).
        $this->assertSame(
            ['right_single_quote', 'right_single_quote', 'right_single_quote', 'right_single_quote'],
            self::kinds("*It*'s `x`'s [b](/u)'s x'*s*\n"),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function locales(): array
    {
        return [
            'en' => ['en', '<p>It’s “q” ‘x’</p>'],
            'de' => ['de', '<p>It’s „q“ ‚x‘</p>'],
            'fr' => ['fr', '<p>It’s «&nbsp;q&nbsp;» ‹&nbsp;x&nbsp;›</p>'],
            'ja' => ['ja', '<p>It’s 「q」 『x』</p>'],
        ];
    }

    #[DataProvider('locales')]
    public function testKeepsTheApostropheUnderTheLocale(string $locale, string $html): void
    {
        $this->assertSame($html, self::localized("It's \"q\" 'x'\n", $locale));
    }

    public function testTakesCloseSingleQuoteAndTheDefaultApostrophe(): void
    {
        $call = SmartQuotes::bundle('de', closeSingleQuote: '!');
        $this->assertSame(
            '<p>It!s ‚x!</p>',
            Carve::render("It's 'x'\n", ...Opts::render(['extensions' => [$call], 'smartTypography' => true])),
        );
        $bare = new ExtensionDefinition('my.quotes', '1', quotes: new QuoteGlyphs('a', 'b', 'c', 'd'));
        $this->assertSame(
            '<p>It’s cxd</p>',
            Carve::render("It's 'x'\n", ...Opts::render(['extensions' => [$bare], 'smartTypography' => true])),
        );
    }

    public function testReachesHeadingIdsPlainTextAndMarkdown(): void
    {
        $this->assertSame("<section id=\"It-s\">\n  <h1>It’s</h1>\n</section>", self::localized("# It's\n", 'de'));
        $options = ['extensions' => [SmartQuotes::bundle('de')]];
        $this->assertSame("It’s ‚x‘\n", Carve::writeTo('plain', Carve::parse("It's 'x'\n"), Opts::of($options)));
        $this->assertSame("It’s ‚x‘\n", Carve::writeTo('markdown', Carve::parse("It's 'x'\n"), Opts::of($options)));
    }

    public function testWritesTheApostropheBackAndLintReportsNoSign(): void
    {
        foreach (["It's '90s\n", "x{% c %}'s\n"] as $source) {
            $this->assertSame($source, Carve::format($source));
        }
        $this->assertSame([], Carve::lint("It's '90s\n", Opts::of(['rules' => ['djot-typography-sign' => 'on']])));
    }
}
