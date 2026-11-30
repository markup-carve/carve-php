<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: a brace in the text of emphasis or strong that opens nothing stays bare, as carve-js writes it: inside
 * no attribute block (C2-I-036, carve-php#6319).
 */
final class BraceInSpanTextTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function provideCanonical(): array
    {
        return [
            'double brace in emphasis in link text' => ['[/{{/](u)', '[/{{/](u)'],
            'brace run before the closer in link text' => ['[{/a\\{\\{/}/}](u)', '[{/a{\\{/}/}](u)'],
            'brace run in strong in link text' => ['[{*a{{\\{*}*}](u)', '[{*a{{\\{*}*}](u)'],
        ];
    }

    #[DataProvider('provideCanonical')]
    public function testWritesTheBracesCarveJsWrites(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source);
        self::assertSame($expected . "\n", $result->source);
        self::assertSame([], $result->diagnostics);
        $tree = json_decode(Carve::toJson($source), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($expected . "\n", Carve::write($tree));
        self::assertSame(Carve::toHtml($source), Carve::toHtml($expected));
    }
}
