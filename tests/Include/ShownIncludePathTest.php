<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Include\Expander;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-068: an include message names the path as the directive wrote it, but for an absolute one.
 */
final class ShownIncludePathTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1?: string}>
     */
    public static function paths(): array
    {
        return [
            'relative' => ['../a.crv'],
            'absolute' => ['/etc/a.crv', '[absolute path]'],
            'URL' => ['http://x/y'],
            'URL with a query' => ['https://x:8080/y.crv?v=1'],
            'scheme without a host' => ['notes:a.crv'],
            'file URI' => ['file:///etc/a.crv'],
            'drive with backslashes' => ['C:\\Users\\a.crv'],
        ];
    }

    #[DataProvider('paths')]
    public function testEveryMessageShowsThePath(string $path, ?string $shown = null): void
    {
        $shown ??= $path;
        $source = '{{ "' . str_replace('\\', '\\\\', $path) . "\" }}\n";
        $refuse = static fn (): IncludeResponse => new IncludeResponse(failure: IncludeFailure::OutsideRoot);
        $messages = static fn (array $diagnostics): array => array_map(static fn (Diagnostic $d): string => $d->message, $diagnostics);

        $this->assertContains(
            'Include "' . $shown . '" could not be resolved.',
            $messages(Carve::renderWithDiagnostics($source)->diagnostics),
        );
        $this->assertContains(
            'Include "' . $shown . '" was not expanded: no include resolver is configured.',
            $messages(Carve::parseWithDiagnostics($source)->diagnostics),
        );
        $this->assertContains(
            'Include "' . $shown . '" was not expanded: the path leads outside the include root.',
            $messages(Carve::parseWithDiagnostics($source, new Options(includes: new Includes($refuse)))->diagnostics),
        );
        $this->assertSame($shown, $this->enginePath($path));
    }

    private function enginePath(string $path): string
    {
        $node = new Node('include');
        $node->f['path'] = $path;

        return Expander::shownPath($node);
    }
}
