<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use PHPUnit\Framework\TestCase;

final class PublicSignatureSnapshotTest extends TestCase
{
    public function testTheReflectionReferenceIsCurrent(): void
    {
        self::assertSame(
            (new PublicSignatureSnapshot())->render(),
            file_get_contents(__DIR__ . '/public-surface.json'),
            'Run php scripts/api-reference.php --write-snapshot after an intentional public API change.',
        );
    }
}
