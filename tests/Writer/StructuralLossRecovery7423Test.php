<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7423, carve-php#7424: where Stage B leaves only a structural loss, the ordinary group repair writes the
 * group, as 0.2.0 and carve-js do.
 */
final class StructuralLossRecovery7423Test extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        return [
            'div title, strong' => ["::: note \"*\\`a* \\`\"\nx\n:::\n"],
            'div title, strong closing on the backtick' => ["::: note \"*a\\`* \\`\"\nx\n:::\n"],
            'div title, emphasis' => ["::: note \"/\\`a/ \\`\"\nx\n:::\n"],
            'div title, link' => ["::: note \"[\\`a](u) \\`\"\nx\n:::\n"],
            'div title, braced strong' => ["::: note \"{*\\`*a*} b\\`\"\nx\n:::\n"],
            'tag in an escaped brace before strong' => ["\\{#a .b} *x*\n"],
            'tag in a brace before emphasis' => ["{#a--\\_} /e/\n"],
            'tag in a brace before a link' => ["{#a--\\-}x [l](u)\n"],
            'tag in a brace before code' => ["{#a---\\-} `c`\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testWriteAndFormatKeepTheSource(string $source): void
    {
        $written = Carve::writeWithDiagnostics(Carve::parse($source));

        WrittenAs::assert($source, $written->source);
        self::assertSame([], $written->diagnostics);
        self::assertSame($source, Carve::format($source));
    }
}
