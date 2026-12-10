<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\TitleInlines;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * The engine render path hands the host a renderer's `withAttrs()` copy without converting its subtree, and a title
 * trim that changes nothing keeps the parsed nodes.
 */
final class EngineHostCopiesTest extends TestCase
{
    public function testACopiedNodeKeepsItsOwnAttributesOnTheEnginePath(): void
    {
        $source = "{#d .x lang=de dir=rtl data-k=v}\n::: details \"Sum\"\nBody.\n:::\n\n{.y}\n::: spoiler \"Hide\"\nSecret.\n:::\n";
        $names = ['carve.details', 'carve.spoilerBlock'];
        $options = ['extensions' => $names, 'renderers' => array_fill_keys($names, 'standard')];

        self::assertSame(
            "<details id=\"d\" class=\"x\" lang=\"de\" dir=\"rtl\" data-k=\"v\">\n  <summary>Sum</summary>\n  <p>Body.</p>\n"
            . "</details>\n<details class=\"spoiler y\">\n  <summary>Hide</summary>\n  <p>Secret.</p>\n</details>",
            Carve::renderWithDocumentTransforms($source, [], Opts::of($options))->html,
        );
    }

    public function testATrimThatChangesNothingKeepsTheParsedNodes(): void
    {
        $first = new Text('Sum ');
        $last = new Strong([new Text('one')]);

        $trimmed = TitleInlines::trimmed([$first, $last]);

        self::assertSame($first, $trimmed[0]);
        self::assertSame($last, $trimmed[1]);
        self::assertSame('a', TitleInlines::trimmed([new Text(' a ')])[0]->value ?? null);
    }
}
