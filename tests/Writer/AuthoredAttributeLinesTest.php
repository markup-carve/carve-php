<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-047: a block that takes its authored source (C2-W-088) keeps its attributes on the one line that the writer wrote.
 */
final class AuthoredAttributeLinesTest extends TestCase
{
    /**
     * @var string A text whose escapes no round settles, so the block takes its authored source.
     */
    private const TEXT = '^[\][][^][]';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sources(): iterable
    {
        yield 'the text of the fuzz run' => [
            "{x1}\n{data-x=1}\n+ ^[a\\][\\]\\]`]`[^][]\\][b](u)[^][]\\ \r\n",
            "{x1 data-x=1}\n+ ^[a\\][\\]\\]`]`[^][]\\][b](u)[^][]\\\n",
        ];

        yield 'two lines' => ["{x1}\n{data-x=1}\n" . self::TEXT . "\n", '{x1 data-x=1}' . "\n" . self::TEXT . "\n"];
        yield 'the canonical order' => ["{.b}\n{#a}\n" . self::TEXT . "\n", "{#a .b}\n" . self::TEXT . "\n"];
        yield 'a term' => [
            "{x1}\n{data-x=1}\n: " . self::TEXT . "\n: d\n",
            "{x1 data-x=1}\n: " . self::TEXT . "\n: d\n",
        ];

        yield 'an attribute line of its own' => [
            "{x1}\n\n{data-x=1}\n" . self::TEXT . "\n",
            "{x1}\n\n{data-x=1}\n" . self::TEXT . "\n",
        ];

        yield 'a text that starts with a brace' => ['{x^}' . self::TEXT . "\n", '{x^}' . self::TEXT . "\n"];
    }

    #[DataProvider('sources')]
    public function testAttributesAreOneLine(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source);

        $this->assertSame($expected, $result->source);
        $this->assertSame([], $result->diagnostics);
        $this->assertSame($expected, Carve::format($expected));
    }
}
