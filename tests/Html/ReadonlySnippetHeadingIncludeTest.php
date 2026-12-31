<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-090: a render that expands a snippet in a heading needs no second parse, which would ask the include resolver
 * again.
 */
final class ReadonlySnippetHeadingIncludeTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function containers(): array
    {
        return [
            'a captioned quote' => ["::: >\n= C {{ \$v }}\n:::\n^ Cap\n"],
            'a captioned quote in a list' => ["- x\n\n  ::: >\n  = C {{ \$v }}\n  :::\n  ^ Cap\n"],
            'a note in a heading of a captioned quote' => ["::: >\n= C ^[n {{ \$v }}]\n:::\n^ Cap\n"],
            'a figure group' => ["::: figure\n= C {{ \$v }}\n:::\n^ Cap\n"],
        ];
    }

    #[DataProvider('containers')]
    public function testTheResolverIsAskedOnce(string $container): void
    {
        foreach (["= A {{ \$v }}\n\n", ''] as $before) {
            $calls = 0;
            $options = new Options(includes: new Includes(static function () use (&$calls): IncludeResponse {
                $calls++;

                return new IncludeResponse("answer $calls\n", 'part.crv');
            }));
            $html = Carve::render("{\$v}: 1\n\n" . $before . $container . "\n{{ part.crv }}\n", $options);

            $this->assertSame(1, $calls);
            $this->assertStringContainsString('answer 1', $html);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function references(): array
    {
        return [
            'a definition' => ["[t][b]\n\n[b]: #dest\n", '<a href="#dest">t</a>'],
            'no target' => ["[t][b]\n", '[t][b]'],
            'an authored id in a note' => ["[^m]: x\n\n  {#own}\n  = B {{ \$v }}\n\ny[^m] [t][B 1]\n", '<a href="#own">t</a>'],
            'an authored id' => ["{#own}\n= B {{ \$v }}\n\n[t][B 1]\n", '<a href="#own">t</a>'],
        ];
    }

    #[DataProvider('references')]
    public function testTheResolverIsAskedOnceWithoutHeadingIds(string $reference, string $expected): void
    {
        $calls = 0;
        $includes = new Includes(static function () use (&$calls): IncludeResponse {
            $calls++;

            return new IncludeResponse("answer $calls\n", 'part.crv');
        });
        $source = "{\$v}: 1\n\n= A {{ \$v }}\n\nx[^n]\n\n[^n]: N\n\n" . $reference;
        $html = Carve::render($source . "\n{{ part.crv }}\n", new Options(headingIds: HeadingIds::Off, includes: $includes));

        $this->assertSame(1, $calls);
        $this->assertStringContainsString('answer 1', $html);
        $this->assertStringContainsString($expected, $html);
        $this->assertSame(
            Engine::toHtml($source, ['headingIds' => 'off']),
            Carve::render($source, new Options(headingIds: HeadingIds::Off)),
        );
    }
}
