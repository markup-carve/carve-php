<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-146: a bare `^` line would read back as text, so a caption that is written as nothing is left out.
 */
final class CaptionWithoutText7502Test extends TestCase
{
    /**
     * @var array
     */
    private const CAPTIONS = [
        '', " \n ", '<p></p>', '<!-- c -->', '<hr>', '<!-- c --><hr>', '<hr><hr>', '<div><hr></div>', '<ul><li><hr></li></ul>',
        '<pre></pre>',
    ];

    /**
     * @return array<string, array{string, string}>
     */
    public static function hosts(): array
    {
        return [
            'an image' => ['<figure><img src="i.png" alt="x"><figcaption>%s</figcaption></figure>', "![x](i.png)\n"],
            'a table' => ['<table><caption>%s</caption><tr><td>x</td></tr></table>', "| x |\n"],
            'a code block' => ['<figure><pre>x</pre><figcaption>%s</figcaption></figure>', "```\nx\n```\n"],
            'a quote' => ['<figure><blockquote>x</blockquote><figcaption>%s</figcaption></figure>', "> x\n"],
        ];
    }

    #[DataProvider('hosts')]
    public function testImportedCaptionIsLeftOut(string $html, string $source): void
    {
        foreach (self::CAPTIONS as $caption) {
            $written = Carve::importDocument(sprintf($html, $caption));
            self::assertSame($source, $written->source, $caption);
            $losses = array_values(array_filter(
                $written->diagnostics,
                static fn ($entry): bool => $entry->code->value === 'structure-unspellable',
            ));
            self::assertSame('/children/0/caption', $losses[0]->path ?? null, $caption);
            foreach ($losses as $loss) {
                self::assertStringStartsWith('/children/0/caption', (string)$loss->path, $caption);
            }
        }
    }

    #[DataProvider('hosts')]
    public function testImageIsKeptAsCaption(string $html, string $source): void
    {
        $written = Carve::importDocument(sprintf($html, '<img src="j.png" alt="y">'));
        self::assertSame($source . "^ ![y](j.png)\n", $written->source);
    }

    /**
     * @return array<string, array{array<array<string, mixed>>, array<string>}>
     */
    public static function blankContents(): array
    {
        $space = ['type' => 'text', 'value' => ' '];

        return [
            'a space' => [[$space], []],
            'an empty text' => [[['type' => 'text', 'value' => '']], []],
            'a soft break' => [[$space, ['type' => 'soft_break'], ['type' => 'text', 'value' => "\t"]], []],
            'empty strong text' => [[['type' => 'strong', 'children' => []]], ['/children/0']],
            'blank small caps' => [[$space, ['type' => 'small_caps', 'children' => [$space]]], ['/children/1']],
        ];
    }

    /**
     * @param array<array<string, mixed>> $children
     * @param array<string> $lost
     */
    #[DataProvider('blankContents')]
    public function testSuppliedCaptionIsLeftOut(array $children, array $lost): void
    {
        $caption = ['type' => 'caption', 'children' => [['type' => 'paragraph', 'children' => $children]]];
        $expected = ['structure-unspellable /children/0/caption'];
        foreach ($lost as $path) {
            $expected[] = 'structure-unspellable /children/0/caption/children/0' . $path;
        }
        foreach (["![x](i.png)\n", "| x |\n", "```\nx\n```\n%% c\n", "> x\n"] as $source) {
            $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true);
            $tree['children'][0]['caption'] = $caption;
            $written = Carve::writeWithDiagnostics(Opts::doc($tree));
            self::assertSame($source, $written->source);
            self::assertSame($expected, array_map(
                static fn ($entry): string => $entry->code->value . ' ' . $entry->path,
                $written->diagnostics,
            ));
        }
    }
}
