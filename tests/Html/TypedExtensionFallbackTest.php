<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Extension nodes with no extension registered, on the readonly path (C2-H-076, C2-H-218): an inline extension is a
 * span of its name, a leaf extension a div of its name.
 */
final class TypedExtensionFallbackTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Options|null}>
     */
    public static function documents(): array
    {
        return [
            'inline extensions' => [":f[*x*]{.c} and :kbd[Ctrl]{lang=de}\n", null],
            'a leaf extension' => ["::kbd[Ctrl *Alt*]{#k .key}\n\ntext\n", new Options(sourceLines: true)],
            'in a list, a quote and under a profile' => [
                "- ::note[in item]\n\n> :f[q]\n\n::a[top]\n",
                new Options(profile: RenderProfile::Comment),
            ],
            'degraded inside a heading under minimal' => ["# Title :f[x]\n\n::a[leaf]\n", new Options(profile: RenderProfile::Minimal)],
        ];
    }

    #[DataProvider('documents')]
    public function testAnUnregisteredExtensionIsWrittenFromTheReadonlyNodes(string $source, ?Options $options): void
    {
        $doc = Carve::parse($source);

        $internal = (new OptionsConverter($options ?? new Options()))->toInternalFor(['parse', 'resolve', 'render']);
        $html = (new TypedHtmlRenderer($internal))->render($doc);

        self::assertNotNull($html);
        self::assertSame(
            EngineOracleFixture::load('TypedExtensionFallbackTest/html')[$this->dataName()],
            $html,
        );
        self::assertSame($html, Carve::render($doc, $options));
        $host = new PhpRender(xhtml: true);
        self::assertSame(
            EngineOracleFixture::load('TypedExtensionFallbackTest/xhtml')[$this->dataName()],
            Carve::render($doc, $options, $host),
        );
    }
}
