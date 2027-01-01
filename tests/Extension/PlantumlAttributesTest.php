<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-024: the extension node holds the attributes of the claimed fence, so its element writes them. C2-X-071: an
 * authored role or name replaces the generated one.
 */
final class PlantumlAttributesTest extends TestCase
{
    /**
     * @return array<string, array{string, string, array<string, string>}>
     */
    public static function fences(): array
    {
        return [
            'plain' => ["```plantuml\nA\n```\n", "<pre class=\"plantuml\" role=\"img\" aria-label=\"plantuml\">A\n</pre>", []],
            'authored' => [
                "{#id .class aria-label=\"Login flow\" data-x=1 onclick=evil() :de}\n```plantuml \"Demo\"\nA\n```\n",
                '<pre id="id" class="plantuml class" lang="de" title="Demo" aria-label="Login flow" data-x="1" role="img">' . "A\n</pre>",
                [],
            ],
            'authored title and role' => [
                "{title=T role=figure}\n```puml \"Demo\"\nA\n```\n",
                "<pre class=\"uml\" title=\"T\" role=\"figure\" aria-label=\"uml\">A\n</pre>",
                ['css_class' => 'uml'],
            ],
            'empty name' => [
                "{aria-label=\"\"}\n```plantuml\nA\n```\n",
                "<pre class=\"plantuml\" aria-label=\"\" role=\"img\">A\n</pre>",
                [],
            ],
            'blank name' => [
                "{aria-labelledby=\" \"}\n```plantuml\nA\n```\n",
                "<pre class=\"plantuml\" aria-labelledby=\" \" role=\"img\">A\n</pre>",
                [],
            ],
            'name by id' => [
                "{aria-labelledby=t}\n```plantuml\nA\n```\n",
                "<pre class=\"plantuml\" aria-labelledby=\"t\" role=\"img\">A\n</pre>",
                [],
            ],
            'captioned' => [
                "{#id .class}\n```plantuml\nA\n```\n^ Cap\n",
                "<figure id=\"id\" class=\"class\">\n  <pre class=\"plantuml\" role=\"img\" aria-label=\"plantuml\">A\n"
                    . "</pre>\n  <figcaption>Cap</figcaption>\n</figure>",
                [],
            ],
        ];
    }

    /**
     * @param string $source
     * @param string $html
     * @param array<string, string> $options
     */
    #[DataProvider('fences')]
    public function testTheElementKeepsTheAttributes(string $source, string $html, array $options): void
    {
        $with = new Options(extensions: [Name::Plantuml->create($options)]);

        self::assertSame($html, Carve::render($source, $with));
        self::assertSame($html, Carve::render(Carve::parse($source, $with), $with));
    }

    public function testStaticModeWritesTheIdOnce(): void
    {
        $html = Carve::render(
            "{#id .class}\n```plantuml\nA\n```\n",
            new Options(extensions: [Name::Plantuml->create()], mode: RenderMode::Static),
        );

        self::assertSame(1, substr_count($html, 'id="id"'));
    }
}
