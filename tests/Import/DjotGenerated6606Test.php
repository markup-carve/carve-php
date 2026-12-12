<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class DjotGenerated6606Test extends TestCase
{
    public function testPercentInsideIdRefusesTheAttributeRun(): void
    {
        $this->assertSame("{\\#a%b}\n\\# T\n", self::fromDjot("{#a%b}\n# T\n"));
        $this->assertSame("{\\#ab%c}\n\\# T\n", self::fromDjot("{#ab%c}\n# T\n"));
    }

    private static function fromDjot(string $source): string
    {
        return Carve::importDocument($source, ...Opts::import(['from' => 'djot']))->source;
    }
}
