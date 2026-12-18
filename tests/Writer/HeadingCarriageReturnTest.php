<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class HeadingCarriageReturnTest extends TestCase
{
    public function testHeadingBecomesAParagraph(): void
    {
        foreach (['= ' => '/children/0', '> ## ' => '/children/0/children/0'] as $prefix => $path) {
            $written = Carve::formatWithDiagnostics($prefix . "\r");
            self::assertCount(1, $written->diagnostics);
            self::assertSame('structure-unspellable', $written->diagnostics[0]->code->value);
            self::assertSame($path, $written->diagnostics[0]->path);
        }
    }

    public function testSurvivingHeadingLosesOnlyTextValue(): void
    {
        $written = Carve::formatWithDiagnostics("= x\r");
        self::assertSame(['/children/0/children/0/value'], array_column($written->diagnostics, 'path'));
    }
}
