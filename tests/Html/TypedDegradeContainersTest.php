<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-165, C2-H-091: blocks a profile degrades inside notes and directives, and degraded description lists and
 * includes, are written from the readonly nodes as the engine writes them.
 */
final class TypedDegradeContainersTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function documents(): array
    {
        return [
            'description list' => ['comment', ":: term\n: desc\n"],
            'captioned include' => ['minimal', "{{ a.crv @code }}\n^ Cap\n"],
            'raw block in a footnotes directive' => ['comment', "x[^q]\n\n[^q]: q\n\n::: footnotes\n``` =latex\n\\x\n```\n:::\n"],
            'raw block last in a note' => ['article', "Ref[^n].\n\n[^n]: lead\n\n    ``` =html\n    <b>r</b>\n    ```\n"],
            'raw block alone in a note' => ['article', "Ref[^n].\n\n[^n]: ``` =latex\n    \\x\n    ```\n"],
            'empty raw block after the host' => [
                'article',
                "Ref[^n].\n\n[^n]: lead\n\n    ``` =latex\n    \\x\n    ```\n\n    ``` =latex\n    ```\n",
            ],
        ];
    }

    #[DataProvider('documents')]
    public function testTheReadonlyRendererWritesTheEnginesBytes(string $profile, string $source): void
    {
        $options = new Options(profile: RenderProfile::from($profile));
        $doc = Carve::parse($source);

        $html = (new TypedHtmlRenderer((new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render'])))->render($doc);

        self::assertNotNull($html);
        self::assertSame(EngineOracleFixture::load('TypedDegradeContainersTest/engine')[$this->dataName()], $html);
    }

    public function testTheBacklinksCloseTheDegradedParagraph(): void
    {
        $html = Carve::render(
            Carve::parse("Ref[^n].\n\n[^n]: lead\n\n    ``` =html\n    <b>r</b>\n    ```\n"),
            new Options(profile: RenderProfile::Article),
        );

        self::assertStringContainsString(
            '<p>&lt;b&gt;r&lt;/b&gt;<a href="#fnref1" role="doc-backlink" aria-label="Back to reference">↩</a></p>',
            $html,
        );
    }
}
