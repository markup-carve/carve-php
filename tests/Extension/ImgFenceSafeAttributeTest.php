<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class ImgFenceSafeAttributeTest extends TestCase
{
    public function testSafeAccessibilityAndDataAttributesReachTheSharedSanitizer(): void
    {
        foreach (['img', 'image'] as $language) {
            $name = 'carve.imgFence.' . $language;
            $options = ['extensions' => [$name], 'renderers' => [$name => 'standard']];
            $svg = '<svg aria-label="1&gt;2" data-note="ok"><rect aria-hidden="true"/></svg>';
            $expected = '<svg xmlns="http://www.w3.org/2000/svg" aria-label="1&gt;2" data-note="ok">'
                . '<rect aria-hidden="true"/></svg>';
            self::assertSame(
                '<img src="data:image/svg+xml,' . rawurlencode($expected) . '" alt="">',
                Carve::render("```$language\n$svg\n```\n", ...Opts::render($options)),
            );
        }
    }

    public function testUnsafeAccessibilityAttributeValueIsStillRemoved(): void
    {
        $svg = '<svg aria-label="url(javascript:alert(1))" onclick="bad()"><rect/></svg>';
        $expected = '<svg xmlns="http://www.w3.org/2000/svg"><rect/></svg>';
        self::assertSame(
            '<img src="data:image/svg+xml,' . rawurlencode($expected) . '" alt="">',
            Carve::render("```img\n$svg\n```\n", ...Opts::render([
                'extensions' => ['carve.imgFence.img'],
                'renderers' => ['carve.imgFence.img' => 'standard'],
            ])),
        );
    }

    public function testOneThousandSafeAttributeVariants(): void
    {
        $attributes = ['aria-label', 'aria-description', 'aria-hidden', 'data-note', 'data-state'];
        $elements = ['svg', 'g', 'rect', 'circle', 'path'];
        $values = ['a', 'Z', '0', 'one', 'two', 'plain text', 'a-b', 'a_b', '1&gt;2', 'safe'];
        $checked = 0;
        foreach (['img', 'image'] as $language) {
            $name = 'carve.imgFence.' . $language;
            $options = ['extensions' => [$name], 'renderers' => [$name => 'standard']];
            foreach ($elements as $element) {
                foreach ($attributes as $attribute) {
                    foreach ($values as $value) {
                        foreach ([false, true] as $siblingFirst) {
                            $pair = $attribute . '="' . $value . '"';
                            $target = $element === 'svg' ? '' : '<' . $element . ' ' . $pair . '/>';
                            $sibling = '<rect/>';
                            $body = $siblingFirst ? $sibling . $target : $target . $sibling;
                            $svg = $element === 'svg' ? '<svg ' . $pair . '>' . $body . '</svg>' : '<svg>' . $body . '</svg>';
                            $expected = str_replace('<svg', '<svg xmlns="http://www.w3.org/2000/svg"', $svg);
                            self::assertSame(
                                '<img src="data:image/svg+xml,' . rawurlencode($expected) . '" alt="">',
                                Carve::render("```$language\n$svg\n```\n", ...Opts::render($options)),
                                $language . ' ' . $element . ' ' . $pair . ' siblingFirst=' . (int)$siblingFirst,
                            );
                            ++$checked;
                        }
                    }
                }
            }
        }
        self::assertSame(1000, $checked);
    }
}
