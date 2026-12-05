<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\OptionError;
use PHPUnit\Framework\TestCase;

final class PreparedLintTest extends TestCase
{
    public function testPreparedSourceReusesItsResolvedTreeAndLintOptions(): void
    {
        $source = "# Heading\n\n[missing][]\n";
        $options = ['upgrade' => true];
        $prepared = Carve::prepareLint($source, $options);

        $this->assertEquals(Carve::parse($source)->children, $prepared->document->children);
        $first = Carve::lint($prepared);
        $this->assertNotEmpty($first);
        $this->assertEquals(Carve::lint($source, $options), $first);
        $this->assertEquals($first, Carve::lint($prepared));
        $this->assertNotEmpty($prepared->document->children);
    }

    public function testPreparedCallRejectsNewLintOptions(): void
    {
        $prepared = Carve::prepareLint("Hello\n");
        $this->expectException(OptionError::class);
        Carve::lint($prepared, ['upgrade' => true]);
    }
}
