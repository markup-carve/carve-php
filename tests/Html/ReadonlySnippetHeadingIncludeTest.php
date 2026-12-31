<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Include\IncludeResponse;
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
}
