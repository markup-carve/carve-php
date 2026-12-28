<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-018, C2-N-020: an include in a footnote outside a `@lines` or `@region` selection is expanded once.
 */
final class IncludeOutsideNotesTest extends TestCase
{
    /**
     * @var array<string, string>
     */
    private const FILES = [
        'a' => "Note text.\n",
        'lines' => "L[^n]\n\n[^n]: {{ a }}\n",
        'region' => "%% #region x\nL[^n]\n%% #endregion x\n\n[^n]: {{ a }}\n",
        'outer' => "{{ lines @lines:1-1 }}\n\nAside.\n",
    ];

    /**
     * @var list<string>
     */
    private array $calls = [];

    /**
     * @param array<string, string> $files
     * @param int|null $count
     */
    private function options(array $files, ?int $count = null): Options
    {
        $this->calls = [];
        $resolver = function (IncludeRequest $request) use ($files): IncludeResponse {
            $this->calls[] = $request->path;

            return isset($files[$request->path])
                ? new IncludeResponse($files[$request->path], $request->path)
                : new IncludeResponse(failure: IncludeFailure::NotFound);
        };

        return new Options(includes: new Includes($resolver, count: $count));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function selections(): array
    {
        return [
            'lines' => ['{{ lines @lines:1-1 }}', ['lines', 'a']],
            'region' => ['{{ region @region:x }}', ['region', 'a']],
            'nested' => ['{{ outer @lines:1-1 }}', ['outer', 'lines', 'a']],
        ];
    }

    /**
     * @param string $source
     * @param list<string> $calls
     */
    #[DataProvider('selections')]
    public function testItIsExpanded(string $source, array $calls): void
    {
        $result = Carve::renderWithDiagnostics($source, $this->options(self::FILES));
        $this->assertStringContainsString('<p>Note text.', $result->html);
        $this->assertSame($calls, $this->calls);
        $this->assertSame([], $result->diagnostics);
    }

    public function testAMissingFileIsReportedAtItsPlace(): void
    {
        $files = self::FILES;
        unset($files['a']);
        $result = Carve::renderWithDiagnostics('{{ lines @lines:1-1 }}', $this->options($files));
        $found = array_map(static fn (Diagnostic $entry): array => [
            $entry->code->value, $entry->file, $entry->range?->startOffset, $entry->range?->endOffset,
        ], $result->diagnostics);
        $this->assertSame([['include-not-found', 'lines', 13, 20], ['include-unresolved', 'lines', 13, 20]], $found);
    }

    public function testItCountsOnceTowardTheCap(): void
    {
        $codes = fn (string $source, int $count): array => array_map(
            static fn (Diagnostic $entry): string => $entry->code->value,
            Carve::parseWithDiagnostics($source, $this->options(self::FILES, $count))->diagnostics,
        );
        $this->assertSame([], $codes('{{ lines @lines:1-1 }}', 2));
        $this->assertSame([], $codes("{{ lines @lines:3-3 }}\n\nM[^n]", 2));
        $this->assertSame(['include-budget'], $codes('{{ lines @lines:1-1 }}', 1));
    }
}
