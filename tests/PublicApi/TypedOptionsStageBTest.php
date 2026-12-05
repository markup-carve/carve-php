<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Diagnostics\TypedDiagnostic;
use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Generated\Option\Includes;
use MarkupCarve\Carve\Generated\Option\PhpImport;
use MarkupCarve\Carve\Generated\Option\Renderers;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Option\Social;
use MarkupCarve\Carve\Generated\Option\StandardRenderer;
use MarkupCarve\Carve\Generated\Option\UrlPolicy;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\LintResult;
use MarkupCarve\Carve\OptionError;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class TypedOptionsStageBTest extends TestCase
{
    public function testNamedPropertiesCoverPinnedRowsAndForwardOptions(): void
    {
        $names = array_keys(Tables::OPTIONS);
        $names[] = 'xrefDisplay';
        $names[] = 'idPrefix';
        sort($names);
        $properties = array_map(
            static fn ($property): string => $property->getName(),
            (new ReflectionClass(Options::class))->getProperties(),
        );
        sort($properties);

        self::assertCount(31, $names);
        self::assertSame($names, $properties);
    }

    public function testDiagnosticEnumCoversPinnedCatalog(): void
    {
        $catalog = json_decode(
            (string)file_get_contents(dirname(__DIR__, 2) . '/spec/data/lint-rules.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $codes = array_keys(Tables::DIAGNOSTICS);
        foreach ($catalog['rules'] as $row) {
            $codes[] = $row['id'];
        }
        $codes = array_values(array_unique($codes));
        sort($codes);
        $actual = array_map(static fn (DiagnosticCode $code): string => $code->value, DiagnosticCode::cases());
        sort($actual);

        self::assertSame($codes, $actual);
    }

    public function testDefaultsAndCopiesAreImmutableAndUseTheLegacyValidator(): void
    {
        $defaults = Options::defaults();
        $edited = $defaults->withProfile(RenderProfile::Article)->withHeadingShift(2)->withRawHtml(true);

        self::assertSame(RenderProfile::Full, $defaults->profile);
        self::assertSame(0, $defaults->headingShift);
        self::assertFalse($defaults->rawHtml);
        self::assertSame(RenderProfile::Article, $edited->profile);
        self::assertSame(2, $edited->toInternal()->headingShift);
        self::assertTrue($edited->toInternal()->rawHtml);
        self::assertSame(Tables::OPTIONS['labels']['default'], $defaults->labels);
        self::assertSame(Tables::OPTIONS['urlPolicy']['default'], $defaults->urlPolicy->toArray());
        self::assertSame(25, (new Options(maxNodes: 25))->maxNodes);
    }

    public function testInvalidCountPreservesTheCurrentRefusalPath(): void
    {
        $this->expectException(OptionError::class);
        $this->expectExceptionMessage('option headingShift: above its maximum 5');
        try {
            new Options(headingShift: 6);
        } catch (OptionError $error) {
            self::assertSame('/headingShift', $error->path);

            throw $error;
        }
    }

    public function testInvalidEnumPreservesTheCurrentRefusalPath(): void
    {
        $this->expectException(OptionError::class);
        $this->expectExceptionMessage('option profile: bad value');
        try {
            new Options(profile: 'not-a-profile');
        } catch (OptionError $error) {
            self::assertSame('/profile', $error->path);

            throw $error;
        }
    }

    public function testNestedOptionsPreserveCurrentRefusalPaths(): void
    {
        $resolver = static fn (): string => '';
        foreach (
            [
                static fn (): Includes => new Includes($resolver, depth: Tables::INCLUDE_DEPTH + 1),
                static fn (): UrlPolicy => new UrlPolicy(allow: ['https'], deny: ['javascript']),
                static fn (): Social => new Social(mentionUrl: 'https://x/{wrong}'),
            ] as $make
        ) {
            try {
                $make();
                self::fail('expected an option refusal');
            } catch (OptionError $error) {
                self::assertContains($error->path, ['/includes', '/urlPolicy', '/social']);
            }
        }
    }

    public function testRendererAndPhpImportCompanionsValidateTheirOwnFields(): void
    {
        $renderers = new Renderers(['carve.tabs' => new StandardRenderer(mode: 'aria')]);
        self::assertSame(['carve.tabs' => ['standard' => ['mode' => 'aria']]], $renderers->toArray());
        self::assertSame(ImportFormat::Markdown, (new PhpImport(
            from: ImportFormat::Markdown,
            preserveHeadingIds: ['published-id'],
        ))->from);

        try {
            new Renderers(['carve.tabs' => new StandardRenderer(mode: 'invalid')]);
            self::fail('expected an invalid renderer refusal');
        } catch (OptionError $error) {
            self::assertSame('/renderers', $error->path);
        }
        try {
            new PhpImport(from: ImportFormat::Djot, math: true);
            self::fail('expected a Markdown-only refusal');
        } catch (OptionError $error) {
            self::assertSame('option math: Markdown or GFM only', $error->getMessage());
        }
    }

    public function testDiagnosticTypedViewKeepsJsonIdentical(): void
    {
        $legacy = new Diagnostic('writer-refused', 'warning', 'render-loss', 'Stopped', '/children/0', 2, 5);
        $typed = TypedDiagnostic::fromLegacy($legacy);

        self::assertInstanceOf(TypedDiagnostic::class, $typed);
        self::assertSame(DiagnosticCode::WriterRefused, $typed->code);
        self::assertSame(Severity::Warning, $typed->severity);
        self::assertSame(Channel::RenderLoss, $typed->channel);
        self::assertSame($legacy->toArray(), $typed->toArray());
        self::assertNull(TypedDiagnostic::fromLegacy(new Diagnostic('custom', 'warning', 'parse', 'x')));
        self::assertSame(['writer-refused'], (new LintResult([$legacy]))->codes());
    }
}
