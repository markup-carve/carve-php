<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7294: a render without diagnostics skips the parse findings; the HTML and the findings of a render that
 * reports them stay as they were.
 */
final class RenderSkipsParseFindings7294Test extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: array<string>}>
     */
    public static function cases(): array
    {
        return [
            'duplicate id' => ["{#x}\n# A\n\n{#x}\nb\n", ['duplicate-id']],
            'duplicate id in a quote' => ["> {#x}\n> a\n>\n> {#x}\n> b\n", ['duplicate-id']],
            'unclosed fence' => ["```js\nx", ['unclosed-code-fence']],
            'duplicate footnote' => ["a[^1]\n\n[^1]: x\n\n[^1]: y\n", ['duplicate-footnote-definition']],
            'no finding' => ["a *b* c\n", []],
        ];
    }

    /**
     * @param string $source
     * @param array<string> $codes
     */
    #[DataProvider('cases')]
    public function testRenderMatchesTheReportingRender(string $source, array $codes): void
    {
        $reported = Carve::renderWithDiagnostics($source);

        $this->assertSame($reported->html, Carve::render($source));
        $this->assertSame(
            $codes,
            array_map(static fn (Diagnostic $d): string => $d->code->value, $reported->diagnostics),
        );
    }
}
