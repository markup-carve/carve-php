<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Diagnostics;

use MarkupCarve\Carve\Block\BlockParser;
use MarkupCarve\Carve\Block\TypedTreeSink;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class TypedFindingsTest extends TestCase
{
    public function testBlockFindingsKeepThePublishedMessagePathAndRange(): void
    {
        $sources = [
            "{table}\n```csv\na,\"b\nc\n```\n",
            "```js\nx",
            "%%\nmissing\n",
            "::: note\nx",
            "::: |\na",
            "::: |\na\n%%%\nc\n:::",
            "::: |\na\n%%%\nc\n",
            "---\na",
            "```js T\nx\n```",
            "```js{.x}\nx\n```",
            "> ```js T\n> x\n> ```\n",
            "- ```js T\n  x\n  ```\n",
            "[a]: /x\n[a]: /y",
            "[^a]: x\n\n[^a]: y",
            "*[A]: x\n*[A]: y",
            "{{ a.crv }}\n",
            "> {{ /a.crv }}\n",
            "{{ https://example.test/a.crv }}\n",
            "{#x}\n# A\n\n{#x}\n# B\n",
            "{#m}\n---yaml\nk: v\n---\n\n{#m}\n---toml\nk = 1\n---\n",
            "{#x}\n> a\n\n{#x}\n- b\n",
            "{\$v}: X\n\n{\$v}: Y\n",
            "{\$v}: X\n{\$v}: Y\n```js\nx\n",
            "[a]: /x\n[a]: /y\n::: |\nx\n",
            "{\$v}: X\n{{ a.crv }}\n{\$v}: Y\n",
            "|{#x} a |{#x} b |\n",
            "| a |{#x}\n| b |{#x}\n",
            "|{#x} a |{#x}\n",
        ];
        foreach ($sources as $source) {
            $expected = array_map(static fn ($entry): array => $entry->jsonSerialize(), Carve::parseWithDiagnostics($source)->diagnostics);
            foreach ([true, false] as $positions) {
                $sink = new TypedTreeSink($source, $positions);
                (new BlockParser($sink))->parse($source);

                self::assertNotNull($sink->root);
                $actual = array_map(static fn ($entry): array => $entry->jsonSerialize(), $sink->findings->finish($sink->root));
                self::assertSame($expected, $actual, $source);
            }
        }
    }

    public function testConfiguredIncludeResolverSuppressesMissingResolverFinding(): void
    {
        $source = "{{ a.crv }}\n";
        $sink = new TypedTreeSink($source, includeResolverConfigured: true);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        self::assertSame([], $sink->findings->finish($sink->root));
    }
}
