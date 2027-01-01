<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8736: a paragraph of raw HTML tags alone in a tight item stays inline raw content.
 */
final class GfmRawRun8736Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function inputs(): iterable
    {
        yield 'an empty element' => ["- <button></button>\n", "- `<button>`{=html}`</button>`{=html}\n"];

        yield 'a blank inside' => ["- <button> </button>\n", "- `<button>`{=html} `</button>`{=html}\n"];

        yield 'a template' => ["- <template></template>\n", "- `<template>`{=html}`</template>`{=html}\n"];

        yield 'before a nested list' => [
            "- <button></button>\n  - b\n",
            "- `<button>`{=html}`</button>`{=html}\n  - b\n",
        ];

        yield 'below a heading' => [
            "- # b\n  <button></button>\n",
            "- = b\n\n  `<button>`{=html}`</button>`{=html}\n",
        ];

        yield 'a tag that GFM import reads' => ["- a\n- <i></i>\n", "- a\n- %%\n"];

        yield 'an HTML block' => ["- <input>\n", "- ```=html\n  <input>\n  ```\n"];
    }

    /**
     * @param string $gfm
     * @param string $source
     */
    #[DataProvider('inputs')]
    public function testSource(string $gfm, string $source): void
    {
        self::assertSame($source, Carve::importDocument($gfm, ...Opts::import(['from' => 'gfm']))->source);
    }
}
