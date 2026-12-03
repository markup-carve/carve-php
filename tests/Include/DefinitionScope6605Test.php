<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class DefinitionScope6605Test extends TestCase
{
    public function testRepeatedFileHasSeparateNotesAfterJsonRoundtrip(): void
    {
        $files = ['n.crv' => "x[^n]\n\n[^n]: Note.\n"];
        $options = [

            'includes' => static fn (array $request): array => [
                'text' => $files[$request['path']],
                'id' => $request['path'],
            ],
        ];
        $source = "{{ n.crv }}\n\n{{ n.crv }}\n";
        $expected = <<<'HTML'
<p>x<a id="fnref1" href="#fn1" role="doc-noteref"><sup>1</sup></a></p>
<p>x<a id="fnref2" href="#fn2" role="doc-noteref"><sup>2</sup></a></p>
<section role="doc-endnotes" aria-label="Footnotes">
  <hr>
  <ol>
    <li id="fn1">
      <p>Note.<a href="#fnref1" role="doc-backlink" aria-label="Back to reference">↩</a></p>
    </li>
    <li id="fn2">
      <p>Note.<a href="#fnref2" role="doc-backlink" aria-label="Back to reference">↩</a></p>
    </li>
  </ol>
</section>
HTML;

        self::assertSame($expected, Carve::render($source, $options));
        $json = Carve::toJson($source, $options);
        self::assertSame($expected, Carve::render(Carve::decodeTree($json)));
    }

    public function testIncludedLinkDefinitionsSurviveJsonRoundtrip(): void
    {
        $files = ['b.crv' => "In [Foo][].\n\n[Foo]: https://e.com\n"];
        $options = [

            'includes' => static fn (array $request): array => [
                'text' => $files[$request['path']],
                'id' => $request['path'],
            ],
        ];
        $source = "= Foo\n\nSee [Foo][].\n\n{{ b.crv }}\n";
        $expected = <<<'HTML'
<section id="Foo">
  <h1>Foo</h1>
  <p>See <a href="#Foo">Foo</a>.</p>
  <p>In <a href="https://e.com">Foo</a>.</p>
</section>
HTML;

        self::assertSame($expected, Carve::render($source, $options));
        self::assertSame($expected, Carve::render(Carve::decodeTree(Carve::toJson($source, $options))));
    }

    public function testRepeatedNestedFileUsesNearestIncludingDefinitions(): void
    {
        $files = [
            'a.crv' => "{{ shared.crv }}\n\n[Foo]: /a\n",
            'b.crv' => "{{ shared.crv }}\n\n[Foo]: /b\n",
            'shared.crv' => "In [Foo][].\n",
        ];
        $options = [

            'includes' => static fn (array $request): array => [
                'text' => $files[$request['path']],
                'id' => $request['path'],
            ],
        ];
        $source = "{{ a.crv }}\n\n{{ b.crv }}\n";
        $expected = "<p>In <a href=\"/a\">Foo</a>.</p>\n<p>In <a href=\"/b\">Foo</a>.</p>";

        self::assertSame($expected, Carve::render($source, $options));
        self::assertSame($expected, Carve::render(Carve::decodeTree(Carve::toJson($source, $options))));
    }
}
