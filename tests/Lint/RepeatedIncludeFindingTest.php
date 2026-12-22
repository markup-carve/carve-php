<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class RepeatedIncludeFindingTest extends TestCase
{
    public function testFirstVisitSuppliesThePathAndChain(): void
    {
        $resolver = static fn (IncludeRequest $request): IncludeResponse => $request->path === 'a'
            ? new IncludeResponse('{{ b }}', 'a')
            : new IncludeResponse(failure: IncludeFailure::NotFound);
        $entries = Carve::lint("{{ a }}\n{{ a }}", new Options(includes: new Includes($resolver)));

        self::assertCount(1, $entries);
        self::assertSame('include-not-found', $entries[0]->code->value);
        self::assertSame('a', $entries[0]->file);
        self::assertSame('/children/0/children/0', $entries[0]->path);
        $first = $entries[0]->includedBy[0] ?? null;
        self::assertSame(0, $first?->range?->startOffset);
    }
}
