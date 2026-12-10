<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use PHPUnit\Framework\TestCase;

/**
 * The API reference never sends a host to the internal `Engine` (carve-php#7174).
 */
final class InternalEngineDocsTest extends TestCase
{
    public function testTheApiReferenceNamesNoInternalEngineCall(): void
    {
        $reference = (string)file_get_contents(dirname(__DIR__, 2) . '/docs/api.md');

        self::assertSame(0, preg_match_all('/(?<![A-Za-z\\\\])Engine::/', $reference));
    }
}
