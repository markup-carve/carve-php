<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class DjotNestedReferenceDiagnosticsTest extends TestCase
{
    public function testTheKeyLossNamesTheFieldInWriterOrder(): void
    {
        $result = Carve::importDocument("# A\n[[q][z]][]\n", ...Opts::import(['from' => 'djot']));
        $messages = array_map(static fn ($entry): string => $entry->message, $result->diagnostics);

        self::assertContains('Carve source cannot spell the field key of a link node here', $messages);
    }
}
