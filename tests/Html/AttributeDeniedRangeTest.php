<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class AttributeDeniedRangeTest extends TestCase
{
    public function testDeniedTokenHasItsOwnRange(): void
    {
        $options = new Options(urlPolicy: new UrlPolicy(allow: ['https']));
        foreach (['[a](u){ping="ftp:x"}', '[ftp:x](u){ping="https:ftp:x ftp:x"}', '![é](u){srcset="v,ftp:x 2x"}'] as $source) {
            $start = strrpos($source, 'ftp:x');
            $finding = Carve::renderWithDiagnostics($source, $options)->diagnostics[0];
            self::assertSame('destination-denied', $finding->code->value);
            self::assertSame($start, $finding->range?->startOffset);
            self::assertSame($start + 5, $finding->range?->endOffset);
        }
    }
}
