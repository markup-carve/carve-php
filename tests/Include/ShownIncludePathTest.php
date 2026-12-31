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
 * C2-N-068: an include message names the path as written; C2-N-013: it shows no host path.
 */
final class ShownIncludePathTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function paths(): array
    {
        return [
            'URL' => ['http://x/y', 'http://x/y'],
            'URL with a port' => ['https://x:8080/y.crv', 'https://x:8080/y.crv'],
            'at sign behind the host' => ['https://x/pkg@1/y.crv', 'https://x/pkg@1/y.crv'],
            'scheme without a host' => ['notes:a.crv', 'notes:a.crv'],
            'relative' => ['../a.crv', '../a.crv'],
            'absolute' => ['/etc/a.crv', '[absolute path]'],
            'file URI' => ['file:///etc/a.crv', '[URI]'],
            'file URI with a host' => ['FILE://localhost/etc/a.crv', '[URI]'],
            'nested file URI' => ['jar:file:/srv/a.jar', '[URI]'],
            'scheme before an absolute path' => ['phar:///srv/a.phar', '[URI]'],
            'scheme before a drive' => ['phar://C:/a.phar', '[URI]'],
            'drive' => ['C:/Users/a.crv', '[URI]'],
            'drive with backslashes' => ['C:\\Users\\a.crv', '[URI]'],
            'password' => ['https://user:secret@x/y', '[URI]'],
            'token as user' => ['https://secret@x/y', '[URI]'],
            'token in the query' => ['https://x/y?token=secret', '[URI]'],
            'escape sequence' => ["http://x/\u{1B}[31m", '[URI]'],
            'C1 control' => ["http://x/\u{9B}31m", '[URI]'],
            'bidirectional override' => ["http://x/\u{202E}y", '[URI]'],
        ];
    }

    #[DataProvider('paths')]
    public function testEveryMessageShowsThePath(string $path, string $shown): void
    {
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

    public function testMalformedUtf8IsNotShown(): void
    {
        $this->assertSame('[URI]', $this->enginePath("http://x/\xFF\x1B[31m"));
    }

    private function enginePath(string $path): string
    {
        $node = new Node('include');
        $node->f['path'] = $path;

        return Expander::shownPath($node);
    }
}
