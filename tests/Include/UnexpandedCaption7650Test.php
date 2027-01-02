<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7650 (C2-N-074, C2-H-165): the caption of an unexpanded include is written as that of a degraded block, and
 * one that leaves no text is dropped.
 */
final class UnexpandedCaption7650Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function captions(): array
    {
        return [
            'comment' => ['{%c%}', ''],
            'two comments' => ['{%c%}{%d%}', ''],
            'comment in emphasis' => ['*{%c%}*', ''],
            'comment in a link' => ['[{%c%}](u)', ''],
            'comment and text' => ['{%c%} x', "\n<p> x</p>"],
            'comment and hard break' => ['{%c%}\\', "\n<p> </p>"],
            'text' => ['cap', "\n<p>cap</p>"],
            'image without text' => ['![](i.png)', "\n<p>[img: ]</p>"],
            'image' => ['a ![b](i.png)', "\n<p>a [img: b]</p>"],
            'raw inline' => ['`<b>`{=html}', "\n<p>&lt;b&gt;</p>"],
            'symbol' => [':x:', "\n<p>:x:</p>"],
            'unresolved reference' => ['</#a>', "\n<p>&lt;/#a&gt;</p>"],
        ];
    }

    #[DataProvider('captions')]
    public function testCaptionOfAnUnexpandedInclude(string $caption, string $html): void
    {
        $source = "{{ a.txt @code }}\n^ " . $caption . "\n";
        $expected = '<p>{{ a.txt @code }}</p>' . $html;

        self::assertSame($expected, Carve::render($source));
        self::assertSame($expected, Engine::renderWithDiagnostics($source, [])->html);
        self::assertSame($expected, Carve::render($source, new Options(profile: RenderProfile::Article)));
    }

    public function testATextlessCaptionInAQuote(): void
    {
        self::assertSame(
            "<blockquote>\n  <p>{{ a.txt @code }}</p>\n</blockquote>",
            Carve::render("> {{ a.txt @code }}\n> ^ {%c%}\n"),
        );
    }

    public function testTheCaptionOfAnExpandedIncludeIsNotWritten(): void
    {
        $source = "{{ a.txt @code:txt }}\n^ Example: *read* this.\n";
        $options = ['includes' => ['resolver' => static fn (): array => ['id' => 'a.txt', 'text' => "a\n"]]];
        foreach (['minimal', 'comment'] as $profile) {
            $given = $options + ['profile' => $profile];
            self::assertSame('<p>{{ a.txt @code:txt }}</p>', Engine::render($source, $given));
            self::assertSame('<p>{{ a.txt @code:txt }}</p>', Engine::renderWithDiagnostics($source, $given)->html);
        }
        $inNote = Engine::render("::: note\n" . $source . ":::\n", $options + ['profile' => 'minimal']);
        self::assertSame('<p>{{ a.txt @code:txt }}</p>', $inNote);
    }
}
