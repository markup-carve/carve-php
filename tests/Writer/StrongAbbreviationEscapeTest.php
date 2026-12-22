<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: a strong that reads as an abbreviation definition takes one backslash, and it gives no kind (carve#8486).
 */
final class StrongAbbreviationEscapeTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function provideStrong(): array
    {
        return [
            'bracket behind the strong' => ['*[e]\: x*[de]: /guide', '*\[e]: x*[de]: /guide'],
            'period behind the strong' => ['*[e]\: x*.', '*\[e]: x*.'],
            'parenthesis behind the strong' => ['*[e]\: x*(de)', '*\[e]: x*(de)'],
            'code in the strong' => ['*[e]\: `c`*-', '*\[e]: `c`*-'],
            'bracket behind an emphasis' => ['*[e]\: x*/i/[g] [h]', '*\[e]: x*/i/[g] [h]'],
            'bracket on a later line' => ["*[e]\\: x*\n[i]", "*\\[e]: x*\n[i]"],
            'definition on a later line' => ["*[e]\\: x*\n[i]: b", "*\\[e]: x*\n\\[i]: b"],
            'no strong' => ['*[e]\: x [de]', '\*[e]: x [de]'],
        ];
    }

    #[DataProvider('provideStrong')]
    public function testStrong(string $input, string $expected): void
    {
        $this->assertSame($expected . "\n", Carve::format($input));
        $this->assertSame($expected . "\n", Carve::format($expected));
    }
}
