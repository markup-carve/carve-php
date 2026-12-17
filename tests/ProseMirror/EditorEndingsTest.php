<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\TestCase;

final class EditorEndingsTest extends TestCase
{
    public function testWindowsEndingsSaveLikeLineFeeds(): void
    {
        $renderer = new ProseMirrorRenderer();
        $bridge = new ProseMirrorToCarve();
        foreach (
            [
                'aLFb', '= aLFb', '[aLFb](/u)', '`aLFb`', '$`aLFb`', 'x ![aLFb](/u) y',
                "```\naLFb\n```", "|= h |\n| aLFb |", '> *aLFb*',
            ] as $source
        ) {
            $json = json_encode($renderer->renderSource($source . "\n"), JSON_THROW_ON_ERROR);
            $lf = $bridge->convert(str_replace('LF', '\n', $json));
            $this->assertSame($lf, $bridge->convert(str_replace('LF', '\r\n', $json)), $source);
            $this->assertStringNotContainsString("\r", $lf);
        }
    }

    public function testMarksCanSeparateThePair(): void
    {
        $bridge = new ProseMirrorToCarve();
        $doc = [
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        ['type' => 'text', 'text' => "a\rb"],
                        ['type' => 'text', 'text' => "\r", 'marks' => [['type' => 'bold']]],
                        ['type' => 'text', 'text' => "\nc"],
                    ],
                ],
            ],
        ];
        $this->assertSame("a\rb\nc\n", $bridge->convert($doc));
    }

    public function testParsedCodeKeepsContentCarriageReturns(): void
    {
        foreach (["```\na\r\r\nb\n```\n", "`a\r\r\nb`\n"] as $source) {
            $doc = (new ProseMirrorRenderer())->renderSource($source);
            $this->assertTrue($doc['content'][0]['attrs']['carve']['$literalCr']);
            $bridge = new ProseMirrorToCarve();
            $this->assertStringContainsString('a\r\nb', json_encode($bridge->savedTree($doc)['tree'], JSON_THROW_ON_ERROR));
        }
    }

    public function testRemovedLiteralDoesNotDisableNormalization(): void
    {
        $doc = (new ProseMirrorRenderer())->renderSource("```\na\r\r\nb\n```\n\nx\n");
        array_shift($doc['content']);
        $doc['content'][0]['content'][0]['text'] = "foo\r\nbar";
        $this->assertSame("foo\nbar\n", (new ProseMirrorToCarve())->convert($doc));
    }

    public function testSplitCarriageReturnStillValidatesMarks(): void
    {
        $doc = (new ProseMirrorRenderer())->renderSource("a\n");
        $doc['content'][0]['content'] = [
            ['type' => 'text', 'text' => "\r", 'marks' => [['type' => 'unknownMark']]],
            ['type' => 'text', 'text' => "\nb"],
        ];
        $this->expectException(CarveOptionError::class);
        (new ProseMirrorToCarve())->convert($doc);
    }

    public function testReplacingLiteralCodeAndClearingItsParagraph(): void
    {
        $doc = (new ProseMirrorRenderer())->renderSource("`a\r\r\nb`\n\nx\n");
        $bridge = new ProseMirrorToCarve();
        $doc['content'][0]['content'] = [['type' => 'text', 'text' => "foo\r\nbar"]];
        $this->assertSame("foo\nbar\n\nx\n", $bridge->convert($doc));
        $doc['content'][0]['content'] = [];
        $this->assertSame("x\n", $bridge->convert($doc));
    }

    public function testLiteralFlagBelongsToTheNestedCodeBlock(): void
    {
        $doc = (new ProseMirrorRenderer())->renderSource("> ```\n> a\r\r\n> b\n> ```\n");
        $quote = $doc['content'][0];
        $this->assertArrayNotHasKey('$literalCr', $quote['attrs']['carve']);
        $this->assertTrue($quote['content'][0]['attrs']['carve']['$literalCr']);
    }
}
