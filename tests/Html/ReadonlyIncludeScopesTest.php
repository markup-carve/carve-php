<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Generated\Option\Includes;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Html\Typed\ReadonlyTransforms;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-053 to C2-N-055: a tree resolved again on readonly nodes looks a link reference, a footnote reference and an
 * abbreviation up in the file of its use first, then outward, as the engine resolves it.
 */
final class ReadonlyIncludeScopesTest extends TestCase
{
    /**
     * @var array<string, string>
     */
    private const FILES = [
        'a.crv' => "A [k] B[^n] HTML.\n\n[k]: /inner\n\n[^n]: Inner note with [^o].\n\n*[HTML]: Inner Markup\n",
        'b.crv' => "Deep [k] and [^n] HTML.\n\n{{ a.crv }}\n\n[^n]: Deep note.\n",
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        $outer = "\n\n[k]: /outer\n\n[^n]: Outer note.\n\n[^o]: Outer o.\n\n*[HTML]: Outer Markup\n";

        return [
            'include after the uses' => ["Main [k] and [^n] HTML.\n\n{{ a.crv }}" . $outer],
            'include before the uses' => ["{{ a.crv }}\n\nMain [k] and [^n] HTML and [^o]." . $outer],
            'nested include' => ["{{ b.crv }}\n\nMain [k][^n]." . $outer],
            'include in a list' => ["- item [k][^n]\n- {{ a.crv }}" . $outer],
            'no outer definitions' => ["{{ b.crv }}\n\nMain [k][^n] HTML.\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testADecodedTreeResolvesPerFile(string $source): void
    {
        $options = self::options();
        $doc = Carve::decodeTree(Carve::encodeTree(Carve::parse($source, $options)));
        $readonly = (new ReadonlyHtml())->result($doc, $options);

        self::assertNotNull($readonly);
        self::assertSame(
            EngineOracleFixture::load('ReadonlyIncludeScopesTest/decoded')[$this->dataName()],
            $readonly->html,
        );
        self::assertStringContainsString('<a href="/inner">k</a>', $readonly->html);
    }

    #[DataProvider('sources')]
    public function testAChangedViewResolvesPerFile(string $source): void
    {
        $options = self::options();
        $append = new DocumentTransform('append', static fn (Document $view): Document => $view->withChildren([
            ...$view->children,
            new Paragraph([new Text('After.')]),
        ]));
        $readonly = (new ReadonlyTransforms())->of($source, [$append], $options, null);

        self::assertNotNull($readonly);
        self::assertSame(
            EngineOracleFixture::load('ReadonlyIncludeScopesTest/changed-view')[$this->dataName()],
            $readonly->html,
        );
        self::assertStringContainsString('<p>After.</p>', $readonly->html);
    }

    private static function options(): Options
    {
        return new Options(includes: new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(
            self::FILES[$request->path],
            $request->path,
        )));
    }
}
