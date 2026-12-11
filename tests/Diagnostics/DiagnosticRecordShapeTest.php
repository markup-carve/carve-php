<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Diagnostics;

use InvalidArgumentException;
use JsonSerializable;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Diagnostics\IncludeSite;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Export\ExportResult;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Json\MigrationResult;
use MarkupCarve\Carve\LayoutResult;
use MarkupCarve\Carve\Merge\MergeResult;
use MarkupCarve\Carve\ParseResult;
use MarkupCarve\Carve\RenderResult;
use MarkupCarve\Carve\SourcePatch\SourcePatchDiagnostic;
use MarkupCarve\Carve\SourcePatch\SourcePatchResult;
use MarkupCarve\Carve\Writer\WriteResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * carve-php#6884: one diagnostic shape (C2-A-173, C2-T-020) and one form for every result record.
 */
final class DiagnosticRecordShapeTest extends TestCase
{
    public function testAnEntryWithoutAPositionHasNoRange(): void
    {
        $entry = new Diagnostic(new RecordCode('unclosed-code-fence'), Severity::Warning, Channel::Parse, 'm', '');

        self::assertNull($entry->range);
        self::assertSame(
            ['code' => 'unclosed-code-fence', 'severity' => 'warning', 'channel' => 'parse', 'message' => 'm', 'path' => ''],
            $entry->jsonSerialize(),
        );
    }

    public function testARangedEntryWritesItsRangeObject(): void
    {
        $site = new IncludeSite('a.crv', new ByteRange(1, 4));
        $range = new ByteRange(0, 3);
        $entry = new Diagnostic(
            new RecordCode('include-cycle'),
            Severity::Error,
            Channel::Parse,
            'm',
            '/children/0',
            $range,
            'b.crv',
            includedBy: [$site],
        );

        self::assertSame(
            '{"code":"include-cycle","severity":"error","channel":"parse","message":"m","path":"/children/0",'
            . '"range":{"startOffset":0,"endOffset":3},"file":"b.crv",'
            . '"includedBy":[{"file":"a.crv","range":{"startOffset":1,"endOffset":4}}]}',
            json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
    }

    public function testAnIncludeSiteWithoutPositionsHasNoRange(): void
    {
        self::assertSame([], (new IncludeSite(null, null))->jsonSerialize());
    }

    public function testKnownCodeReadsOnlyCatalogCodes(): void
    {
        $known = new Diagnostic(new RecordCode('unclosed-code-fence'), Severity::Warning, Channel::Parse, 'm');
        $engine = new Diagnostic(new RecordCode('import-construct-read'), Severity::Info, Channel::ImportAssessment, 'm');

        self::assertSame(DiagnosticCode::UnclosedCodeFence, $known->knownCode());
        self::assertNull($engine->knownCode());
    }

    public function testParsedEntriesCarryARange(): void
    {
        $result = Carve::parseWithDiagnostics("```\ncode\n");

        self::assertSame(['unclosed-code-fence'], $result->codes());
        self::assertInstanceOf(ByteRange::class, $result->diagnostics[0]->range);
        self::assertSame(DiagnosticCode::UnclosedCodeFence, $result->diagnostics[0]->knownCode());
    }

    public function testAnInvalidRangeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ByteRange(4, 2);
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function records(): array
    {
        $classes = [
            Diagnostic::class, IncludeSite::class, ByteRange::class, ParseResult::class, LayoutResult::class,
            RenderResult::class, WriteResult::class, ExportResult::class, MergeResult::class, SourcePatchResult::class,
            SourcePatchDiagnostic::class, MigrationResult::class,
        ];

        return array_combine($classes, array_map(static fn (string $class): array => [$class], $classes));
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('records')]
    public function testEveryRecordIsAFinalReadonlyJsonValue(string $class): void
    {
        $reflection = new ReflectionClass($class);

        self::assertTrue($reflection->isFinal());
        self::assertTrue($reflection->isReadOnly());
        self::assertTrue($reflection->implementsInterface(JsonSerializable::class));
        self::assertFalse($reflection->hasMethod('toArray'));
    }

    public function testResultsSerializeTheirRecord(): void
    {
        $parsed = Carve::parseWithDiagnostics("```\ncode\n");
        $json = json_decode((string)json_encode($parsed), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($json);
        self::assertSame(['tree', 'diagnostics', 'suppressedDiagnostics'], array_keys($json));
        self::assertSame(json_decode(Carve::encodeTree($parsed->tree), true), $json['tree']);
        self::assertSame($parsed->diagnostics[0]->jsonSerialize(), $json['diagnostics'][0]);
        $rendered = Carve::renderWithDiagnostics("```\ncode\n");
        self::assertSame(['html', 'diagnostics', 'suppressedDiagnostics'], array_keys($rendered->jsonSerialize()));
        $written = Carve::writeWithDiagnostics($parsed->tree);
        self::assertSame(['source', 'diagnostics'], array_keys($written->jsonSerialize()));
        $imported = Carve::importDocument('<p>a</p>');
        self::assertInstanceOf(JsonSerializable::class, $imported);
        self::assertSame(['tree', 'source', 'diagnostics', 'suppressedDiagnostics'], array_keys($imported->jsonSerialize()));
        self::assertSame([], (new ReflectionClass(ImportResult::class))->hasMethod('toArray') ? ['toArray'] : []);
    }
}
