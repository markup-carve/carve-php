<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownExport;
use MarkupCarve\Carve\Json\TypedSources;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkdownNestedSeparated8039Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function rows(): array
    {
        return [
            'host reproduction' => ['a {*b {/c/} d*} e', "a **b *c* d** e\n"],
            'emphasis inside strong' => ['{*a {/b/} c*}', "**a *b* c**\n"],
            'strong inside emphasis' => ['{/a {*b*} c/}', "*a **b** c*\n"],
            'underscore text in emphasis' => ['{*a {/b_c/} d_e*}', "**a *b_c* d_e**\n"],
            'underscore text in strong' => ['{/a {*b_c*} d_e/}', "*a **b_c** d_e*\n"],
            'GFM underscore emphasis in strong' => ['*a /b/ c*', "**a *b* c**\n"],
            'GFM underscore strong in emphasis' => ['/a *b* c/', "*a **b** c*\n"],
            'inner edge spaces retain HTML' => ['{*a {/ b /} c*}', "**a <em> b </em> c**\n"],
            'touching runs retain HTML' => ['{*{/{/x/}/}*}', "**<em>*x*</em>**\n"],
        ];
    }

    #[DataProvider('rows')]
    public function testMarkdownKeepsSeparatedNestedMarks(string $source, string $expected): void
    {
        $tree = Carve::parse($source);
        self::assertSame($expected, Carve::writeTo('markdown', $tree));
        $typed = (new TypedMarkdownExport(EngineOptions::from([])))->export($tree, TypedSources::origin($tree));
        self::assertNotNull($typed);
        self::assertSame($expected, $typed->output);
    }
}
