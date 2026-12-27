<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Html\HtmlRenderer;
use MarkupCarve\Carve\Json\TreeReader;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-009, C2-H-013: the mark of a footnote carries the language and the direction of its node.
 */
final class FootnoteLanguageTest extends TestCase
{
    public function testSourceLanguageWinsOverAKey(): void
    {
        $html = Carve::render("^[Hallo]{:de lang=en} [^x]{:fr}\n\n[^x]: Hello\n");

        self::assertStringContainsString('<a id="fnref1" href="#fn1" role="doc-noteref" lang="de"><sup>1</sup></a>', $html);
        self::assertStringContainsString('<a id="fnref2" href="#fn2" role="doc-noteref" lang="fr"><sup>2</sup></a>', $html);
    }

    public function testTreeDirectionInBothRenderers(): void
    {
        $json = str_replace('"lang":"de"', '"lang":"de","dir":"rtl"', Carve::encodeTree(Carve::parse('^[Hallo]{:de}')));
        $node = TreeReader::read($json, []);
        self::assertNotNull($node);

        foreach ([Carve::render(Carve::decodeTree($json)), HtmlRenderer::render($node, EngineOptions::from([]))] as $html) {
            self::assertStringContainsString('role="doc-noteref" lang="de" dir="rtl"><sup>1</sup>', $html);
        }
    }
}
