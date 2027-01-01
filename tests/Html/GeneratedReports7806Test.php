<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResolver;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-129, C2-H-205, C2-N-079: what a render reports, and in which order.
 */
final class GeneratedReports7806Test extends TestCase
{
    /**
     * @param string $source
     * @param array<string, mixed> $map
     * @param array<string> $expected
     */
    #[DataProvider('sources')]
    public function testReportsInTheOrderTheRenderReachesThem(string $source, array $map, array $expected): void
    {
        [$options, $host] = Opts::render(Corpus::caseOptions(['options' => $map, 'files' => ['b.crv' => ['text' => "x\n"]]]));
        $rendered = Carve::renderWithDiagnostics($source, $options, $host);

        $this->assertSame($expected, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $rendered->diagnostics,
        ));
    }

    public function testAnIncludeInAContainerWithARendererIsReportedOnce(): void
    {
        $resolver = new class implements IncludeResolver {
            public function resolve(IncludeRequest $request): IncludeResponse
            {
                return new IncludeResponse("x\n", 'mem:x');
            }
        };
        $options = new Options(roundtrip: true, extensions: [Name::Details], includes: new Includes($resolver));
        $rendered = Carve::renderWithDiagnostics("::: details \"S\"\n{{ b.crv }}\n:::\n", $options);

        $this->assertStringContainsString('<details>', $rendered->html);
        $this->assertSame(['include-expanded-roundtrip'], array_map(
            static fn (Diagnostic $entry): string => $entry->code->value,
            $rendered->diagnostics,
        ));
    }

    /**
     * @param string $before
     * @param string $after
     * @param list<string> $templates
     */
    #[DataProvider('diffs')]
    public function testADiffWritesEachSnippetDefinitionOnce(string $before, string $after, array $templates): void
    {
        $html = Carve::renderDiff(Carve::parse($before), Carve::parse($after), new Options(roundtrip: true));
        preg_match_all('~<template data-carve-snippets>(.*?)</template>~s', $html, $found);

        self::assertSame($templates, $found[1]);
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function diffs(): iterable
    {
        $one = "{\$v}: [k](/w)\n\n";
        $two = "{\$a}: p {{ \$b }}\n\n{\$b}: x\n\n";

        yield 'text in front of a use' => [$one . "a {{ \$v }}\n", $one . "n a {{ \$v }}\n", ['{$v}: [k](/w)']];

        yield 'new definition and use' => ["z\n", $one . "z\n\na {{ \$v }}\n", ['{$v}: [k](/w)']];

        yield 'snippet in a snippet' => [
            $two . "a {{ \$a }}\n",
            $two . "n a {{ \$a }}\n",
            ['{$a}: p {{ $b }}', '{$b}: x'],
        ];
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string>}>
     */
    public static function sources(): iterable
    {
        yield 'two expanded includes' => [
            "{{ b.crv }}\n\n{{ b.crv }}\n",
            ['roundtrip' => true],
            ['include-expanded-roundtrip /children/0', 'include-expanded-roundtrip /children/1'],
        ];

        yield 'heading above level 6 behind another loss' => [
            "x `q`{=latex}\n\n====== h\n",
            ['headingShift' => 2],
            ['heading-shift-above-6 /children/1', 'raw-format-dropped /children/0/children/1'],
        ];

        yield 'snippet definition outside the profile' => [
            "{\$v}: b\n\n{{ \$v }}\n",
            ['profile' => 'comment'],
            ['profile-construct-degraded /children/0'],
        ];

        yield 'snippet definition in the profile' => [
            "{\$v}: b\n\n{{ \$v }}\n",
            ['profile' => 'article'],
            [],
        ];
    }
}
