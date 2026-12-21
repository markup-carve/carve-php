<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class WriterCharacterBoundariesTest extends TestCase
{
    public function testBareAttributeValues(): void
    {
        $this->assertStable("{a=\r}\nx");
        $this->assertStable("{a=b\rc}\nx");
        $this->assertStable("[x]{a=b\rc}");
        $this->assertStable("{a=\"b\tc\"}\nx");
    }

    public function testUnresolvedAttributeText(): void
    {
        foreach (["\r", "\f", "\u{FEFF}", "\u{2028}", "\u{2000}"] as $value) {
            foreach (['[][a]', '![x][]'] as $reference) {
                $source = $reference . '{k=' . $value . '}';
                $this->assertSame('<p>' . $source . '</p>', Carve::render($source));
            }
        }
        $this->assertSame('<p>[][a]{k="a b"}</p>', Carve::render('[][a]{k="a b"}'));
    }

    public function testBareDelimitedCell(): void
    {
        foreach (['csv' => ',', 'tsv' => "\t"] as $format => $separator) {
            foreach (["\ra", "a\rb", "a\r" . $separator . 'b', '"a' . $separator . 'b"', '"a""b"'] as $row) {
                $this->assertStable("{table}\n```" . $format . "\n" . $row . "\n```");
            }
        }
    }

    public function testDelimitedFenceWithTrailingContent(): void
    {
        foreach (['csv', 'tsv'] as $format) {
            $open = "{table}\n```" . $format . "\n";
            $this->assertSame($open . "```\v\n```\n", Carve::format($open . "```\v"));
            $this->assertStable($open . "  ````\v \n```");
            $this->assertStable("{table}\n````" . $format . "\n  ``` \n````");
        }
    }

    public function testBackslashBeforeCarriageReturn(): void
    {
        $this->assertStable("[\\\r--]");
        $this->assertStable("[\\\r...]");
        $this->assertStable("> [a\\\r--]");
    }

    private function assertStable(string $input): void
    {
        $first = Carve::formatWithDiagnostics($input);
        $this->assertSame($input . "\n", $first->source);
        $this->assertSame([], $first->diagnostics);
        $this->assertSame($first->source, Carve::format($first->source));
    }
}
