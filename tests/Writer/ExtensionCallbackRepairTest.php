<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Spoiler;
use PHPUnit\Framework\TestCase;

final class ExtensionCallbackRepairTest extends TestCase
{
    public function testRepairAcceptsAnExtensionWithCallbacks(): void
    {
        $source = "  e\\]*{.c}}\\[f](x)[][k\\\\[] l](x){.c}[a\n  e\\]*}\\[f](x)[k\\\\[] l](x){.c}[a\n\n[x]: /u";

        $result = Carve::formatWithDiagnostics($source, ['extensions' => [Spoiler::bundle()]]);

        $this->assertSame([], $result->diagnostics);
        $this->assertSame($result->source, Carve::format($result->source, ['extensions' => [Spoiler::bundle()]]));
    }
}
