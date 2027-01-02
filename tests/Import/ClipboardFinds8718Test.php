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
        $block = '<p data-carve-snippet="1:block:$b" style="break-before:page"></p>';
        $kept = $break . "\n" . '{{ $b }}' . "\n";

        return [
            'pre in a link' => ['word', '<a href="x"><pre>' . $use . '</pre></a>' . $second, '[[{{ $a }}]{}](x)' . $break],
            'a pre that is the carrier' => [
                'word', '<a href="x"><pre data-carve-snippet="1:inline:$a">x</pre></a>' . $second, '[{{ $a }}](x)' . $break,
            ],
            'pre in a heading' => ['word', '<h2><pre>' . $use . '</pre></h2>' . $second, '== [{{ $a }}]{}' . $break],
            'pre in a block' => [
                'word', '<div><pre>' . $use . 'x</pre></div>' . $second, ":::\n```\nx\n```\n:::\n\n" . '{{ $a }}' . "\n",
            ],
            'two copies' => ['word', '<p>' . $use . '</p>' . $second, '{{ $a }}' . $break],
            'a break in front of the first copy' => [
                'word', '<div><p class="div-label" style="break-before:page">' . $use . 'x</p></div>' . $second,
                ":::\n{.page-break}\n***\n\n{.div-label}\n" . '{{ $a }}x' . "\n:::" . $break,
            ],
            'unread in a table cell' => ['word', '<table><tr><td><pre>' . $use . 'x</pre></td></tr></table>' . $block, '| x |' . $kept],
            'unread in a note reference' => [
                'word', '<p>a<a role="doc-noteref" href="#fn1">' . $use . '</a></p>' . $block, 'a[^1]' . $kept,
            ],
            'unread in a cross-reference' => [
                'google-docs', '<p>a<a data-carve-xref="y" href="#y">' . $use . '</a></p>' . $block, 'a</#y>' . $kept,
            ],
            'unread beside list items' => ['word', '<ul>' . $use . '<li>a</li></ul>' . $block, '- a' . $kept],
            'unread in a list marker' => [
                'word', '<p style="mso-list:l0 level1 lfo1"><span style="mso-list:Ignore">1.' . $use . '</span>a</p>' . $block,
                '. a' . $kept,
            ],
            'weight with a fraction' => [
                'google-docs',
                '<p>x <span style="font-weight:700.0">b</span> <span style="font-weight:+6e2">c</span> '
                . '<span style="font-weight:400.5">d</span></p>',
                "x *b* *c* d\n",
            ],
            'negative weight' => [
                'google-docs', '<p>x <span style="font-weight:-700">b</span></p>', "x [b]{style=\"font-weight: -700\"}\n",
            ],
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
