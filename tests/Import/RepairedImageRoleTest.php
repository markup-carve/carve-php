<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Import\HtmlImporter;
use PHPUnit\Framework\TestCase;

final class RepairedImageRoleTest extends TestCase
{
    public function testWrappedAltDoesNotBecomeBlockImageAfterReferenceRepair(): void
    {
        $html = '<p><img src="/o" alt="x' . "\n" . '%% y" data-carve-ref="r" data-carve-ref-shortcut></p>';
        $result = HtmlImporter::import($html);

        self::assertArrayNotHasKey('role', $result->document['children'][0]);
        self::assertSame('full', $result->document['children'][0]['children'][0]['refForm']);
        self::assertSame(
            ['import-carrier-ignored'],
            array_map(static fn ($entry): string => $entry->code, $result->diagnostics),
        );
    }
}
