<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117, C2-A-131: no source spells the resource manifest of a document, so the write reports it.
 */
final class DocumentResourcesLossTest extends TestCase
{
    public function testTheResourcesAreReportedBesideTheOtherRootFields(): void
    {
        $resources = '[{"id":"map","mediaType":"image/png","digest":"sha256:' . str_repeat('0', 64) . '"}]';

        self::assertSame(
            ['field-unspellable /resources Carve source cannot spell the resources field of a document node here'],
            $this->losses('"resources":' . $resources),
        );
        self::assertSame([
            'field-unspellable /attrs Carve source cannot spell the attrs field of a document node here',
            'field-unspellable /lang Carve source cannot spell the lang field of a document node here',
            'field-unspellable /resources Carve source cannot spell the resources field of a document node here',
        ], $this->losses('"attrs":{"id":"book"},"lang":"de","resources":' . $resources));
    }

    public function testAnEmptyManifestOfAnEmptyDocumentIsReported(): void
    {
        $result = Carve::writeWithDiagnostics(Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[],"resources":[]}'));

        self::assertSame("\n", $result->source);
        self::assertSame(['/resources'], array_column($result->diagnostics, 'path'));
    }

    /**
     * @return list<string>
     */
    private function losses(string $fields): array
    {
        $result = Carve::writeWithDiagnostics(Carve::decodeTree(
            '{"type":"document","astVersion":"3.0",' . $fields
            . ',"children":[{"type":"paragraph","children":[{"type":"text","value":"a"}]}]}',
        ));
        self::assertSame("a\n", $result->source);

        return array_values(array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path . ' ' . $entry->message,
            $result->diagnostics,
        ));
    }
}
