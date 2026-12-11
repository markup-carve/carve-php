<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Ports carve-js import/test/html-code-raw-7236.test.ts.
final class HtmlCodeRaw7236Test extends TestCase
{
    /**
     * @return array<string, array{string, string, array<string>}>
     */
    public static function cases(): array
    {
        return [
            'script in pre code' => ['<pre><code>a<script>secret</script>b</code></pre>', "```\nab\n```\n", ['script']],
            'style in pre code' => ['<pre><code>a<style>secret</style>b</code></pre>', "```\nab\n```\n", ['style']],
            'noscript in pre code' => ['<pre><code>a<noscript>secret</noscript>b</code></pre>', "```\nab\n```\n", ['noscript']],
            'noscript in pre' => ['<pre>a<noscript>secret</noscript>b</pre>', "```\nab\n```\n", ['noscript']],
            'style in inline code' => ['<p><code>a<style>s</style>b</code></p>', "`ab`\n", ['style']],
            'template in pre code' => ['<pre><code>a<template>secret</template>b</code></pre>', "```\nab\n```\n", ['template']],
            'comment in pre code' => ['<pre><code>a<!-- c -->b</code></pre>', "```\nab\n```\n", ['#comment']],
            'nested script in inline code' => ['<p><code>a<b>x<script>secret</script>y</b>b</code></p>', "`axyb`\n", ['script']],
            'raw span in inline code' => ['<p><code>a<span data-carve-raw="html">secret</span>b</code></p>', "`ab`\n", ['span']],
            'input in pre code' => ['<pre><code>a<input type="text">b</code></pre>', "```\nab\n```\n", ['input']],
            'script after pre code' => ['<pre><code>ab</code><script>secret</script></pre>', "```\nab\n```\n", ['script']],
            'script outside code' => ['<p>a<script>secret</script>b</p>', "ab\n", ['script']],
            'style before pre code' => [
                '<pre><style>secret</style><code>a<script>secret</script>b</code></pre>',
                "```\nab\n```\n",
                ['style', 'script'],
            ],
        ];
    }

    /**
     * @param string $html
     * @param string $source
     * @param array<string> $dropped
     */
    #[DataProvider('cases')]
    public function testDropsRawDescendants(string $html, string $source, array $dropped): void
    {
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));

        self::assertSame($source, $result->source);
        self::assertSame($dropped, array_values(array_map(
            static fn ($diagnostic): string => $diagnostic->foreignType ?? '',
            array_filter($result->diagnostics, static fn ($diagnostic): bool => $diagnostic->code->value === 'import-element-dropped'),
        )));
    }

    public function testRawHtmlKeepsCodeValue(): void
    {
        $result = Carve::importDocument(
            '<pre><code>a<script>secret</script>b</code></pre>',
            ...Opts::import(['from' => 'html', 'rawHtml' => true]),
        );

        self::assertSame("```\nasecretb\n```\n", $result->source);
        self::assertSame([], array_values(array_filter(
            $result->diagnostics,
            static fn ($diagnostic): bool => $diagnostic->code->value === 'import-element-dropped',
        )));
    }
}
