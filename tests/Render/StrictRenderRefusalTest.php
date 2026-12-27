<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use Closure;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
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
        self::assertSame($losses - min($cap, $losses), $result->suppressedDiagnostics);
        self::assertRefused(static fn (): string => Carve::render($source, $options), $cap);
        self::assertRefused(static fn (): string => Engine::render($source, $options), $cap);
        if ($extension !== 'failing claim') {
            $tree = Carve::parse($source);
            self::assertRefused(static fn (): string => Carve::render($tree, $options), $cap);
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

    /**
     * @param \Closure(): string $render
     * @param int $cap
     */
    private static function assertRefused(Closure $render, int $cap): void
    {
        try {
            $render();
        } catch (CarveRenderError $error) {
            self::assertLessThanOrEqual($cap, count($error->diagnostics));

            return;
        }
        self::fail('The render was not refused');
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
