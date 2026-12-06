<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class Port01GfmUrlsTest extends TestCase
{
    public function testAMarkdownDestinationKeepsWhatCarveReadsLiterallyE1(): void
    {
        // 0.1.18: AMarkdownDestinationKeepsWhatCarveReadsLiterallyTest, E1; carve-php#6222.
        $result = Carve::importDocument('see https://example.com/[a]b here', ...Opts::import(['from' => 'gfm']));
        $this->assertSame("see [https://example.com/[a]b](https://example.com/%5Ba%5Db) here\n", $result->source);
        $this->assertSame(
            '<p>see <a href="https://example.com/%5Ba%5Db">https://example.com/[a]b</a> here</p>',
            Carve::render($result->source),
        );
    }

    public function testMarkdownImportDestinationDivergencesC5(): void
    {
        // 0.1.18: MarkdownImportDestinationDivergencesTest, C5; carve#7038.
        $result = Carve::importDocument('see https://e.com/[x](y) z', ...Opts::import(['from' => 'gfm']));
        $this->assertSame(
            '<p>see <a href="https://e.com/%5Bx%5D(y)">https://e.com/[x](y)</a> z</p>',
            Carve::render($result->source),
        );
    }

    public function testAMarkdownAutolinkIsNotAnHtmlBlockWithSpace(): void
    {
        // 0.1.18: Converter/AMarkdownAutolinkIsNotAnHtmlBlockTest, "a space inside the brackets stays text".
        $result = Carve::importDocument('<https://foo.bar/baz bim>', ...Opts::import(['from' => 'gfm']));
        $this->assertSame(
            '<p>&lt;<a href="https://foo.bar/baz">https://foo.bar/baz</a> bim&gt;</p>',
            Carve::render($result->source),
        );
    }

    public function testAMarkdownAutolinkKeepsItsMeaningAfterEscapedAngle(): void
    {
        // 0.1.18: Converter/AMarkdownAutolinkKeepsItsMeaningTest, "an escaped opening bracket".
        $result = Carve::importDocument('\\<https://example.com>', ...Opts::import(['from' => 'gfm']));
        $this->assertSame(
            '<p>&lt;<a href="https://example.com&gt;">https://example.com&gt;</a></p>',
            Carve::render($result->source),
        );
    }

    public function testGfmBareUrlKeepsNonSpacePathCharacters(): void
    {
        // GFM 6.9 includes both `>` and a backslash before the next whitespace or `<`.
        $urls = [
            'https://example.com/path>tail' => 'https://example.com/path&gt;tail',
            'https://example.com/path\\.tail' => 'https://example.com/path\\.tail',
        ];
        foreach ($urls as $input => $href) {
            $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));
            $this->assertStringContainsString('href="' . $href . '"', Carve::render($result->source));
        }
    }

    public function testGfmBareUrlRequiresAHostAndKeepsPathPunctuation(): void
    {
        foreach (['https://@', 'https://:bad', 'www.@'] as $input) {
            $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));
            $this->assertStringNotContainsString('<a ', Carve::render($result->source));
        }
        $urls = [
            'https://e.com/a`b' => 'https://e.com/a`b',
            'https://e.com/a%b' => 'https://e.com/a%b',
            'https://e.com/a{b' => 'https://e.com/a{b',
        ];
        foreach ($urls as $input => $href) {
            $result = Carve::importDocument($input, ...Opts::import(['from' => 'gfm']));
            $this->assertStringContainsString('href="' . $href . '"', Carve::render($result->source));
        }
    }
}
