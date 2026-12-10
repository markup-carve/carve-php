<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * `renderers: {name: 'standard'}` on the library API, as EXT-128 to EXT-135 call it and as `--extensions` does.
 */
final class StandardRendererOptionTest extends TestCase
{
    public function testGlossaryRowRendersTheTermItRegisters(): void
    {
        $source = "See :term[API].\n\n::: glossary\n:: API\n: An interface.\n:::\n";
        $html = Carve::render(
            $source,
            ...Opts::render(['extensions' => ['carve.glossary'], 'renderers' => ['carve.glossary' => 'standard']]),
        );

        $this->assertStringStartsWith("<p>See <a href=\"#gloss-API\" class=\"term\">API</a>.</p>\n", $html);
    }

    public function testCiteModeMatchesTheCommandLine(): void
    {
        $source = "See :cite[doe]{locator=\"p. 4\"}.\n\n::: references\n:: doe\n: Doe.\n:::\n";
        $options = ['extensions' => ['carve.cite'], 'renderers' => ['carve.cite' => ['standard' => ['mode' => 'author-date']]]];

        $this->assertStringStartsWith(
            '<p>See (<a href="#ref-doe" data-cite-key="doe">1</a>, p. 4).</p>',
            Carve::render($source, ...Opts::render($options)),
        );
    }

    public function testUnknownCiteModeIsRefused(): void
    {
        $this->expectException(CarveOptionError::class);
        Carve::render(
            "a\n",
            ...Opts::render(['extensions' => ['carve.cite'], 'renderers' => ['carve.cite' => ['standard' => ['mode' => 'xx']]]]),
        );
    }
}
