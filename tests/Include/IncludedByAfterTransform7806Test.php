<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-020: every entry with a `file` carries the include sites, also where a document transform changed the view.
 */
final class IncludedByAfterTransform7806Test extends TestCase
{
    public function testAParseEntryKeepsItsIncludeSites(): void
    {
        $options = new Options(includes: new Includes(
            static fn ($request): IncludeResponse => new IncludeResponse("{\$v}: a\n\n{\$v}: b\n", $request->path),
            'main.crv',
        ));
        $transform = new DocumentTransform(
            't',
            static fn (Document $doc): Document => $doc->withChildren([...$doc->children, new Paragraph([new Text('z')])]),
        );

        $plain = Carve::renderWithDiagnostics("{{ s.crv }}\n", $options)->diagnostics;
        $changed = Carve::renderWithDocumentTransforms("{{ s.crv }}\n", [$transform], $options)->diagnostics;

        self::assertCount(1, $changed);
        self::assertSame('duplicate-snippet', $changed[0]->code->value);
        self::assertSame('s.crv', $changed[0]->file);
        self::assertNotNull($changed[0]->includedBy);
        self::assertEquals($plain[0]->includedBy, $changed[0]->includedBy);
    }
}
