<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Diagnostics;

use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\SourcePatch\SourcePatchDiagnostic;
use PHPUnit\Framework\TestCase;

final class TypedPublicCode7267Test extends TestCase
{
    public function testCatalogAndExtensionCodesRemainWireStrings(): void
    {
        $catalog = new Diagnostic(
            new RecordCode(DiagnosticCode::WriterRefused),
            Severity::Warning,
            Channel::RenderLoss,
            'refused',
        );
        $extension = new Diagnostic(
            new RecordCode('vendor-finding'),
            Severity::Info,
            Channel::ImportAssessment,
            'imported',
        );
        $patch = new SourcePatchDiagnostic(new RecordCode(DiagnosticCode::WriterRefused), '', 'refused');

        self::assertSame(DiagnosticCode::WriterRefused, $catalog->code->known());
        self::assertNull($extension->code->known());
        self::assertSame('writer-refused', $catalog->jsonSerialize()['code']);
        self::assertSame('vendor-finding', $extension->jsonSerialize()['code']);
        self::assertSame('writer-refused', $patch->jsonSerialize()['code']);
        $catalogFromString = new Diagnostic(
            new RecordCode('writer-refused'),
            Severity::Warning,
            Channel::RenderLoss,
            'refused',
        );
        self::assertSame('writer-refused', $catalogFromString->code->value);
    }
}
