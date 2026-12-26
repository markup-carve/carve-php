<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Diagnostics\TypedDiagnostic;
use MarkupCarve\Carve\Generated\OptionArrays;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Import\ImportLimitError;
use MarkupCarve\Carve\LintResult;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\Labels;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Option\Renderers;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Option\Social;
use MarkupCarve\Carve\Option\StandardRenderer;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use TypeError;

final class TypedOptionsStageBTest extends TestCase
{
    public function testNamedPropertiesCoverPinnedRowsAndForwardOptions(): void
    {
        $names = array_keys(Tables::OPTIONS);
        sort($names);
        $properties = array_map(
            static fn ($property): string => $property->getName(),
            (new ReflectionClass(Options::class))->getProperties(),
        );
        sort($properties);

        self::assertCount(33, $names);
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
        self::assertSame(2, (new OptionsConverter($edited))->toInternal()->headingShift);
        self::assertTrue((new OptionsConverter($edited))->toInternal()->rawHtml);
        self::assertEquals(new Labels(), $defaults->labels);
        self::assertSame(Tables::OPTIONS['urlPolicy']['default'], (new OptionArrays())->urlPolicy($defaults->urlPolicy));
        $htmlImport = new Options(maxNodes: 25);
        self::assertSame(25, (new OptionsConverter($htmlImport))->toHtmlImportArray()['maxNodes']);
        try {
            (new OptionsConverter($htmlImport))->toInternal();
            self::fail('a HTML-only budget must not be discarded');
        } catch (CarveOptionError $error) {
            self::assertSame('option maxNodes: HTML only', $error->getMessage());
        }
    }

    public function testInvalidCountPreservesTheCurrentRefusalPath(): void
    {
        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('option headingShift: above its maximum 5');
        try {
            new Options(headingShift: 6);
        } catch (CarveOptionError $error) {
            self::assertSame('/headingShift', $error->path);

            throw $error;
        }
    }

    public function testConstructorRequiresEnumCases(): void
    {
        $this->expectException(TypeError::class);
        new Options(profile: 'article');
    }

    public function testNestedOptionsPreserveCurrentRefusalPaths(): void
    {
        $resolver = static fn (): string => '';
        foreach (
            [
                static fn (): Includes => new Includes($resolver, depth: Tables::INCLUDE_DEPTH + 1),
                static fn (): Includes => new Includes($resolver, count: Tables::INCLUDE_COUNT + 1),
                static fn (): UrlPolicy => new UrlPolicy(allow: ['https'], deny: ['javascript']),
                static fn (): Social => new Social(mentionUrl: 'https://x/{wrong}'),
            ] as $make
        ) {
            try {
                $make();
                self::fail('expected an option refusal');
            } catch (CarveOptionError $error) {
                self::assertContains($error->path, ['/includes', '/urlPolicy', '/social']);
            }
        }
    }

    public function testSocialContextPreservesArraysAndExplicitNull(): void
    {
        $arrayContext = new Social(resolveMention: static fn (): null => null, context: new JsonValue('{"tenant":1}'));
        $nullContext = new Social(resolveMention: static fn (): null => null, context: new JsonValue('null'));

        self::assertSame('{"tenant":1}', (new OptionArrays())->social($arrayContext)['context']->json);
        self::assertTrue(array_key_exists('context', (new OptionArrays())->social($nullContext)));
        self::assertTrue((new OptionArrays())->social($nullContext)['context']->isNull());
        self::assertFalse(array_key_exists('context', (new OptionArrays())->social(new Social())));
        self::assertTrue((new OptionsConverter(new Options(social: $nullContext)))->toInternal()->socialHasContext);
    }

    public function testHtmlImportAdapterCarriesTheNodeBudget(): void
    {
        $this->expectException(ImportLimitError::class);
        Carve::importDocument('<p>hello</p>', Opts::of((new OptionsConverter(new Options(maxNodes: 0)))->toHtmlImportArray()));
    }

    public function testRendererAndPhpImportCompanionsValidateTheirOwnFields(): void
    {
        $renderers = new Renderers(['carve.toc' => new StandardRenderer()]);
        self::assertSame(['carve.toc' => 'standard'], (new OptionArrays())->renderers($renderers));
        self::assertSame(ImportFormat::Markdown, (new PhpImport(
            from: ImportFormat::Markdown,
            preserveHeadingIds: ['published-id'],
        ))->from);

        try {
            new Renderers(['carve.unknown' => new StandardRenderer()]);
            self::fail('expected an invalid renderer refusal');
        } catch (CarveOptionError $error) {
            self::assertSame('/renderers', $error->path);
        }
        try {
            new PhpImport(from: ImportFormat::Djot, math: true);
            self::fail('expected a Markdown-only refusal');
        } catch (CarveOptionError $error) {
            self::assertSame('option math: Markdown or GFM only', $error->getMessage());
        }
    }

    public function testDiagnosticTypedViewKeepsJsonIdentical(): void
    {
        $legacy = new Diagnostic(
            new RecordCode('writer-refused'),
            Severity::Warning,
            Channel::RenderLoss,
            'Stopped',
            '/children/0',
            new ByteRange(2, 5),
        );
        $typed = TypedDiagnostic::fromLegacy($legacy);

        self::assertInstanceOf(TypedDiagnostic::class, $typed);
        self::assertSame(DiagnosticCode::WriterRefused, $typed->code);
        self::assertSame(Severity::Warning, $typed->severity);
        self::assertSame(Channel::RenderLoss, $typed->channel);
        self::assertSame($legacy->jsonSerialize(), $typed->jsonSerialize());
        self::assertNull(TypedDiagnostic::fromLegacy(new Diagnostic(new RecordCode('custom'), Severity::Warning, Channel::Parse, 'x')));
        self::assertSame(['writer-refused'], (new LintResult([$legacy]))->codes());
    }
}
