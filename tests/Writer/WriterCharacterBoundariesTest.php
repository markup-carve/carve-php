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

    private function assertStable(string $input): void
    {
        $first = Carve::formatWithDiagnostics($input);
        $this->assertSame($input . "\n", $first->source);
        $this->assertSame([], $first->diagnostics);
        $this->assertSame($first->source, Carve::format($first->source));
    }
}
