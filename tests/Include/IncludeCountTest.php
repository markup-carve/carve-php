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
use PHPUnit\Framework\TestCase;

/**
 * C2-N-067: one expansion tests at most 1,000 includes, refused ones too.
 */
final class IncludeCountTest extends TestCase
{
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
     * @return list<string>
     */
    private function parseCodes(string $source, Options $options): array
    {
        return array_map(
            static fn (Diagnostic $entry): string => $entry->code->value,
            Carve::parseWithDiagnostics($source, $options)->diagnostics,
        );
    }

    public function testInclude1000IsTheLastThatCallsTheResolver(): void
    {
        $options = $this->options(['a' => "x\n"]);
        $this->assertSame([], $this->parseCodes(str_repeat("{{ a }}\n\n", 1000), $options));
        $this->assertCount(1000, $this->calls);

        $options = $this->options(['a' => "x\n"]);
        $diagnostics = Carve::parseWithDiagnostics(str_repeat("{{ a }}\n\n", 1001), $options)->diagnostics;
        $this->assertCount(1000, $this->calls);
        $this->assertCount(1, $diagnostics);
        $this->assertSame('include-budget', $diagnostics[0]->code->value);
        $this->assertSame(
            'Include "a" was not expanded: the document reaches the cap of 1000 includes.',
            $diagnostics[0]->message,
        );
    }

    public function testRefusedAndNestedIncludesCountAndAnEarlierCauseKeepsItsCode(): void
    {
        $options = $this->options(['a' => "{{ b }}\n\n{{ gone }}\n", 'b' => "x\n"], 4);
        $source = "{{ a @lines:5-2 }}\n\n{{ a }}\n\n{{ a @lines:5-2 }}\n\n{{ b }}";
        $this->assertSame(
            ['include-option-invalid', 'include-not-found', 'include-option-invalid', 'include-budget'],
            $this->parseCodes($source, $options),
        );
        $this->assertSame(['a', 'b', 'gone'], $this->calls);
    }

    public function testRenderCountsOnceForItsPasses(): void
    {
        $files = ['a' => "x\n"];
        $this->assertSame("<p>x</p>\n<p>x</p>\n<p>{{ a }}</p>", Carve::render("{{ a }}\n\n{{ a }}\n\n{{ a }}", $this->options($files, 2)));
        $snippet = "%% x\n\n{{ a }}\n\n{{ a }}\n\n{{ a }}\n\nSee [^n].\n\n[^n]: {{ a }}\n";
        $this->assertStringContainsString('<p>{{ a }}</p>', Carve::render($snippet, $this->options($files, 2)));
        $this->assertSame('<p>{{ a }}</p>', Carve::render('{{ a }}', $this->options($files, 0)));
    }

    public function testFilesThatIncludeEachOtherEndAtTheCap(): void
    {
        $all = [];
        $chain = [];
        for ($i = 0; $i < 12; $i++) {
            $chain['f' . $i] = "x\n\n" . str_repeat('{{ f' . ($i + 1) . " }}\n\n", 8);
            $all['f' . $i] = 'x';
            for ($j = 0; $j < 12; $j++) {
                $all['f' . $i] .= "\n\n{{ f" . $j . ' }}';
            }
        }
        foreach ([$all, $chain] as $files) {
            Carve::render('{{ f0 }}', $this->options($files));
            $this->assertLessThanOrEqual(1000, count($this->calls));
        }
    }

    public function testLintTakesALoweredCount(): void
    {
        $result = Carve::lint("{{ a }}\n\n{{ a }}", $this->options(['a' => "x\n"], 1));
        $codes = array_map(static fn (Diagnostic $entry): string => $entry->code->value, $result);
        $this->assertSame(['include-budget'], $codes);
    }
}
