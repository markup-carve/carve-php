<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use Closure;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * C2-H-130, C2-H-205: every loss that is not allowed refuses a strict render, kept in the record or not.
 */
final class StrictRenderRefusalTest extends TestCase
{
    /**
     * @return array<string, array{string, string, int, int}> The extension, the source, the cap and the number of losses.
     */
    public static function losses(): array
    {
        return [
            'a loss past a cap of 0' => ['unchanged', '[x](javascript:x)', 0, 1],
            'two losses past a cap of 1' => ['unchanged', '[x](javascript:x) [y](javascript:y)', 1, 2],
            'a failed document transform' => ['failing document', 'x', 100, 1],
            'a failed document transform past a cap of 0' => ['failing document', 'x', 0, 1],
            'a failed document transform and a loss' => ['failing document', '[x](javascript:x)', 1, 2],
            'a failed claim' => ['failing claim', "::: sku\nx\n:::", 100, 1],
            'a failed claim past a cap of 0' => ['failing claim', "::: sku\nx\n:::", 0, 1],
        ];
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function allowed(): array
    {
        return array_map(static fn (array $case): array => array_slice($case, 0, 3), self::losses());
    }

    #[DataProvider('losses')]
    public function testALossRefusesTheRender(string $extension, string $source, int $cap, int $losses): void
    {
        $options = new Options(extensions: [self::extension($extension)], strictLosses: true, maxLosses: $cap);

        $result = Carve::renderWithDiagnostics($source, $options);
        self::assertSame('', $result->html);
        self::assertCount(min($cap, $losses), $result->diagnostics);
        foreach ($result->diagnostics as $entry) {
            self::assertSame(Severity::Error, $entry->severity);
        }
        self::assertSame($losses - min($cap, $losses), $result->suppressedDiagnostics);
        self::assertRefused(static fn (): string => Carve::render($source, $options), $result->diagnostics);
        self::assertRefused(static fn (): string => Engine::render($source, $options), $result->diagnostics);
        if ($extension !== 'failing claim') {
            $tree = Carve::parse($source);
            self::assertRefused(static fn (): string => Carve::render($tree, $options), $result->diagnostics);
        }
    }

    #[DataProvider('allowed')]
    public function testAnAllowedLossDoesNotRefuseTheRender(string $extension, string $source, int $cap): void
    {
        $options = new Options(
            extensions: [self::extension($extension)],
            strictLosses: true,
            maxLosses: $cap,
            allowLosses: [DiagnosticCode::ExtensionTransformFailed, DiagnosticCode::DestinationDenied],
        );
        $result = Carve::renderWithDiagnostics($source, $options);

        self::assertNotSame('', $result->html);
        self::assertSame([], $result->diagnostics);
        self::assertSame(0, $result->suppressedDiagnostics);
        self::assertSame($result->html, Carve::render($source, $options));
        self::assertSame($result->html, Engine::render($source, $options));
    }

    public function testTheRefusalOfARenderAndADiffHoldsTheLosses(): void
    {
        $source = "====== A\n\n[x](javascript:y)";
        $tree = Carve::parse($source);
        $other = Carve::parse("z\n\n" . $source);
        foreach ([0, 1, 100] as $maxLosses) {
            $options = new Options(headingShift: 1, strictLosses: true, maxLosses: $maxLosses);
            $losses = Carve::renderWithDiagnostics($source, $options)->diagnostics;
            self::assertCount(min(2, $maxLosses), $losses);
            self::assertRefused(static fn (): string => Carve::render($source, $options), $losses);
            self::assertRefused(static fn (): string => Carve::render($tree, $options), $losses);
            self::assertRefused(static fn (): string => Carve::renderDiff($tree, $tree, $options), $losses);
            self::assertRefused(static fn (): string => Carve::renderDiff($other, $tree, $options), $losses);
        }
    }

    /**
     * @param \Closure(): string $render
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses
     */
    private static function assertRefused(Closure $render, array $losses): void
    {
        try {
            $render();
        } catch (CarveRenderError $error) {
            self::assertSame(self::spelled($losses), self::spelled($error->diagnostics));

            return;
        }
        self::fail('The render was not refused');
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     *
     * @return array<string>
     */
    private static function spelled(array $entries): array
    {
        return array_map(
            static fn (Diagnostic $entry): string => $entry->severity->value . ' ' . $entry->code->value . ' ' . $entry->message,
            $entries,
        );
    }

    private static function extension(string $kind): ExtensionDefinition
    {
        $fail = static fn (): never => throw new RuntimeException('no');

        return match ($kind) {
            'unchanged' => new ExtensionDefinition(
                'org.example.a',
                '1.0',
                documentTransform: static fn (Document $view): Document => $view,
            ),
            'failing document' => new ExtensionDefinition('org.example.b', '1.0', documentTransform: $fail),
            default => new ExtensionDefinition(
                'org.example.c',
                '1.0',
                matcher: new Matcher(BlockExtensionForm::Div, 'sku'),
                transform: $fail,
            ),
        };
    }
}
