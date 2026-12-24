<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Import\HtmlImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Snippet carriers in a `<pre>` beside page breaks (C2-M-014, C2-M-124) and form feeds in a `style` (C2-M-102).
 */
final class ClipboardFinds8718Test extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function cases(): array
    {
        $use = '<span data-carve-snippet="1:inline:$a"></span>';
        $second = '<p>' . $use . '<br style="break-before:page"></p>';
        $break = "\n\n{.page-break}\n***\n";

        return [
            'pre in a link' => ['word', '<a href="x"><pre>' . $use . '</pre></a>' . $second, '[[{{ $a }}]{}](x)' . $break],
            'pre in a heading' => ['word', '<h2><pre>' . $use . '</pre></h2>' . $second, '== [{{ $a }}]{}' . $break],
            'pre in a block' => [
                'word', '<div><pre>' . $use . 'x</pre></div>' . $second, ":::\n```\nx\n```\n:::\n\n" . '{{ $a }}' . "\n",
            ],
            'two copies' => ['word', '<p>' . $use . '</p>' . $second, '{{ $a }}' . $break],
            'form feed beside a name' => [
                'google-docs', "<p>x <span style='color:red;\f font-weight\f:bold'>b</span></p>", "x *b*{style=\"color: red\"}\n",
            ],
            'form feed beside a value' => [
                'google-docs', "<p>x <span style='color:\fred\f;font-weight:\fbold\f'>b</span></p>", "x *b*{style=\"color: red\"}\n",
            ],
            'form feed beside a comment' => [
                'word', "<!--StartFragment--><p style='\f/* a */\f;mso-y:1;\fcolor\f:/* b */red\f'>b</p>",
                "{style=\"/* a */; color: /* b */red\"}\nb\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testSource(string $adapter, string $html, string $expected): void
    {
        self::assertSame($expected, HtmlImporter::import($html, ['adapter' => $adapter])->source);
    }
}
