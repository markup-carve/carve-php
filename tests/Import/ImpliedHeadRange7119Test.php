<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Import\HtmlParser;
use PHPUnit\Framework\TestCase;

final class ImpliedHeadRange7119Test extends TestCase
{
    public function testTheTitleTokenStartsTheImpliedHead(): void
    {
        $head = $this->headRange('<html><title onclick=x>');
        self::assertSame([6, 23], $head);
    }

    public function testAnExplicitAncestorClosePrecedesLaterSiblings(): void
    {
        $this->requireHtml5();
        $prefixes = ['<html>', '<html lang=en>', '<!doctype html><html>'];
        $tags = ['title', 'style', 'template', 'noframes'];
        $siblings = ['', '<p>z</p>', '<div>z</div>'];
        foreach ($prefixes as $prefix) {
            foreach ($tags as $tag) {
                foreach ($siblings as $sibling) {
                    $head = $prefix . '<' . $tag . '>x</' . $tag . '>';
                    $input = $head . '</html>' . $sibling;
                    self::assertSame([strlen($prefix), strlen($head)], $this->headRange($input), $input);
                }
            }
        }
    }

    public function testAnEarlierSourceSiblingCannotReverseTheRange(): void
    {
        self::assertSame([14, 30], $this->headRange('<html></head> <title>x</title>'));
    }

    public function testBodyParagraphPrecedesALateBodyOpener(): void
    {
        $this->requireHtml5();
        self::assertSame([6, 22], $this->headRange('<html><title>x</title><p>z</p><body id=a>'));
    }

    public function testHeadStartsBeforeALateHtmlOpener(): void
    {
        $this->requireHtml5();
        self::assertSame([15, 37], $this->headRange('<!doctype html><title>x</title><html>'));
    }

    public function testLateHeadContentExtendsPastAnInterveningSibling(): void
    {
        $this->requireHtml5();
        self::assertSame([6, 46], $this->headRange('<html><style>a</style></head> <style>b</style>'));
    }

    public function testHeadChildrenAcross648PrefixesAndSiblings(): void
    {
        $this->requireHtml5();
        $tags = ['title', 'style', 'template', 'noframes'];
        $prefixes = ['<html>', '<html lang=en>', '<!doctype html><html>'];
        $gaps = ['', ' ', "\t"];
        $contents = ['x', 'é', "x\ny"];
        $siblings = ['', '<p>x</p>', '<div>x</div>', '<body><p>x</p></body>', '<section>x</section>', '<h2>x</h2>'];
        $count = 0;
        foreach ($tags as $tag) {
            foreach ($prefixes as $prefix) {
                foreach ($gaps as $gap) {
                    foreach ($contents as $content) {
                        foreach ($siblings as $sibling) {
                            $before = $prefix . $gap;
                            $head = $before . '<' . $tag . '>' . $content . '</' . $tag . '>';
                            $html = $head . $sibling;
                            self::assertSame([strlen($before), strlen($head)], $this->headRange($html), $html);
                            $count++;
                        }
                    }
                }
            }
        }
        self::assertSame(648, $count);
    }

    /**
     * @return array{int, int}|null
     */
    private function headRange(string $html): ?array
    {
        foreach (HtmlImporter::import($html)->diagnostics as $entry) {
            if ($entry->code->value === 'import-element-dropped' && $entry->foreignType === 'head') {
                return [$entry->range?->startOffset, $entry->range?->endOffset];
            }
        }

        return null;
    }

    private function requireHtml5(): void
    {
        if (!HtmlParser::html5()) {
            self::markTestSkipped('The HTML4 fallback builds a different recovered tree.');
        }
    }
}
