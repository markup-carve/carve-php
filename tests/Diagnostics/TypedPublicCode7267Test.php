<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Diagnostics;

use MarkupCarve\Carve\Ast\EditorSession;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveException;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\SourcePatch\SourcePatchDiagnostic;
use PHPUnit\Framework\TestCase;

final class TypedPublicCode7267Test extends TestCase
{
    public function testEmptyCodeUsesPublicOptionError(): void
    {
        try {
            new RecordCode('');
            self::fail('An empty diagnostic code must be refused');
        } catch (CarveOptionError $error) {
            self::assertInstanceOf(CarveException::class, $error);
            self::assertSame('code', $error->option);
            self::assertSame('/code', $error->path);
        }
    }

    public function testEditorPriorTreeUsesPublicOptionError(): void
    {
        try {
            new EditorSession('new source', priorTree: Carve::parse('old source'));
            self::fail('A mismatched prior tree must be refused');
        } catch (CarveOptionError $error) {
            self::assertSame('priorTree', $error->option);
            self::assertSame('/priorTree', $error->path);
        }
    }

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
