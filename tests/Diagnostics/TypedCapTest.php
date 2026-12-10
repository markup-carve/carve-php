<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Diagnostics;

use MarkupCarve\Carve\Block\BlockParser;
use MarkupCarve\Carve\Block\TypedTreeSink;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\TypedCap;
use MarkupCarve\Carve\EngineOptions as Options;
use PHPUnit\Framework\TestCase;

final class TypedCapTest extends TestCase
{
    public function testIncludeCauseCapMatchesPublicParse(): void
    {
        $source = str_repeat("{{ a.crv }}\n\n", 120);
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        foreach ([100, 3] as $limit) {
            $options = Options::from([], ['parse', 'resolve']);
            $options->includeDiagnostics = $limit;
            [$entries, $suppressed] = (new TypedCap())->apply($sink->findings->finish($sink->root), $options);
            self::assertCount($limit, $entries);
            self::assertSame(120 - $limit, $suppressed);
            if ($limit === 100) {
                $public = Carve::parseWithDiagnostics($source);
                self::assertSame($public->suppressedDiagnostics, $suppressed);
                self::assertSame(
                    array_map(static fn ($entry): array => $entry->jsonSerialize(), $public->diagnostics),
                    array_map(static fn ($entry): array => $entry->jsonSerialize(), $entries),
                );
            }
        }
    }
}
