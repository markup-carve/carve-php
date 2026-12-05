<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TypeRatchetTest extends TestCase
{
    public function testAnUncountedSuppressionCannotEnterTheBaseline(): void
    {
        $this->expectException(RuntimeException::class);
        (new TypeRatchet())->phpstanBaselineCount("parameters:\n\tignoreErrors:\n\t\t-\n\t\t\tmessage: '#error#'\n");
    }

    public function testAnInlineSuppressionCannotEnterTheBaseline(): void
    {
        $this->expectException(RuntimeException::class);
        (new TypeRatchet())->phpstanBaselineCount("parameters:\n\tignoreErrors:\n\t\t- '#error#'\n");
    }

    public function testStaticMethodsInAnonymousClassesCountAsSourceDebt(): void
    {
        $counts = (new TypeRatchet())->count(__DIR__ . '/fixtures');

        self::assertSame(1, $counts['source']['static_methods']);
    }
}
