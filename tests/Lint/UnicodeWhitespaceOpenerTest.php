<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UnicodeWhitespaceOpenerTest extends TestCase
{
    /**
     * @return array<string, array{string, int}>
     */
    public static function spaces(): array
    {
        return [
            'space' => [' ', 7],
            'tab' => ["\t", 7],
            'no-break space' => ["\u{00A0}", 8],
        ];
    }

    public function testRetainedByteOrderMarkIsTextOnEitherSide(): void
    {
        $source = "\\[a]: \u{FEFF}/u more\n\n[a][]";
        self::assertNotContains('unclosed-inline-emphasis', array_map(
            static fn (Diagnostic $finding): string => $finding->code->value,
            Carve::lint($source),
        ));
        self::assertSame([], Carve::lint("a\u{FEFF}*x"));
        $finding = Carve::lint("/a\u{FEFF}")[0];
        self::assertSame('unclosed-inline-emphasis', $finding->code->value);
        self::assertSame([0, 1], [$finding->range?->startOffset, $finding->range?->endOffset]);
    }

    public function testNextLineIsNotEcmaWhitespace(): void
    {
        $source = "\\[a]: \u{0085}/u\n\n[a][]";
        $codes = array_map(static fn ($finding): string => $finding->code->value, Carve::lint($source));

        self::assertNotContains('unclosed-inline-emphasis', $codes);
    }

    public function testAnyCharacterClassStillMatchesNextLine(): void
    {
        $codes = array_map(
            static fn ($finding): string => $finding->code->value,
            Carve::lint("{% if x\u{0085} %}"),
        );

        self::assertContains('braced-comment-in-a-template-source', $codes);
    }

    public function testOtherUnicodeSpacesAreText(): void
    {
        foreach (["\u{202F}", "\u{2003}", "\u{2028}", "\u{3000}", "\f", "\v"] as $space) {
            self::assertSame([], Carve::lint("x{$space}/u more"), bin2hex($space));
        }
    }

    #[DataProvider('spaces')]
    public function testUnclosedEmphasisAfterUnicodeWhitespace(string $space, int $offset): void
    {
        $source = "\\[a]: {$space}/u more\n\n[a][]";
        $findings = array_values(array_filter(
            Carve::lint($source),
            static fn ($finding): bool => $finding->code->value === 'unclosed-inline-emphasis',
        ));

        self::assertCount(1, $findings);
        self::assertSame([$offset, $offset + 1], [$findings[0]->range?->startOffset, $findings[0]->range?->endOffset]);
    }
}
