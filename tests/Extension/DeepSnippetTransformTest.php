<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class DeepSnippetTransformTest extends TestCase
{
    public function testGlossaryInsideExpandedContents(): void
    {
        $open = str_repeat('[', 150);
        $close = str_repeat(']{.x}', 150);
        foreach ([2, 3] as $copies) {
            $source = '';
            for ($i = 0; $i < $copies; $i++) {
                $body = $i + 1 === $copies ? ':term[API]' : '{{ $s' . ($i + 1) . ' }}';
                $source .= '{$s' . $i . '}: ' . $open . $body . $close . "\n";
            }
            $source .= "\nSee {{ \$s0 }}.\n\n::: glossary\n:: API\n: An interface.\n:::\n";
            $extensions = ['carve.glossary', 'carve.term'];
            $options = Opts::render([
                'extensions' => $extensions,
                'renderers' => ['carve.glossary' => 'standard', 'carve.term' => 'standard'],
            ]);
            $html = '<p>See ' . str_repeat('<span class="x">', 150 * $copies)
                . '<a href="#gloss-API" class="term">API</a>' . str_repeat('</span>', 150 * $copies)
                . ".</p>\n<div class=\"glossary\">\n  <dl class=\"glossary\">\n"
                . "    <dt id=\"gloss-API\">API</dt>\n    <dd>An interface.</dd>\n  </dl>\n</div>";
            self::assertSame($html, Carve::render($source, ...$options));
            $tree = Carve::parse($source, Opts::of(['extensions' => $extensions]));
            self::assertSame($html, Carve::render($tree, ...$options));
        }
    }
}
