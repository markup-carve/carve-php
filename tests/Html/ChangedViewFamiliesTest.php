<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Html\Typed\ReadonlyTransforms;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\RenderResult;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-053 to C2-X-055: changed views the readonly path used to leave to the engine render as the engine renders them:
 * a heading shift over registered extensions (C2-H-208), extension nodes no extension claims (C2-X-032), and the own
 * lines of captioned blocks under `sourceLines` in a view copied from the parse (C2-H-062).
 */
final class ChangedViewFamiliesTest extends TestCase
{
    /**
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function views(): array
    {
        $tabs = ['extensions' => ['carve.tabs'], 'renderers' => ['carve.tabs' => 'standard']];
        $tabbed = ":::: tabs\n::: tab \"A\"\n= In\n:::\n::::\n\n= Out\n";
        $cite = "*[doe]: exp\n\nSee :cite[doe].\n\n::: references\n:: doe\n: Doe.\n:::\n";
        $captioned = "= Top\n\n{.c}\n```php\n\$a = 1;\n```\n^ The app.\n";

        return [
            'shift over a claimed extension' => [$tabbed, [...$tabs, 'headingShift' => 1], 'source'],
            'shift over a claimed extension, roundtrip' => [$tabbed, [...$tabs, 'headingShift' => 2, 'roundtrip' => true], 'source'],
            'shift over a claimed extension with a snippet copy, roundtrip' => [
                $tabbed . "\n{\$s}: *Hi*\n\n{{ \$s }}\n",
                [...$tabs, 'headingShift' => 1, 'roundtrip' => true],
                'source',
            ],
            'shift over a registered extension' => [
                $cite,
                ['extensions' => ['carve.cite'], 'renderers' => ['carve.cite' => 'standard'], 'headingShift' => 1],
                'source',
            ],
            'unclaimed inline extension' => ["Press :kbd[Tab].\n", [], 'source'],
            'unclaimed inline extension, parsed' => ["Press :kbd[Tab].\n", [], 'parsed'],
            'unclaimed inline extension, decoded' => ["Press :kbd[Tab].\n", [], 'decoded'],
            'unclaimed leaf extension' => ["::a[x *y*]{}\n", [], 'source'],
            'unclaimed leaf extension, decoded' => ["::a[x *y*]{#i}\n", [], 'decoded'],
            'captioned block under sourceLines and a shift, parsed' => [$captioned, ['sourceLines' => true, 'headingShift' => 1], 'parsed'],
            'captioned block under sourceLines and a shift, source' => [$captioned, ['sourceLines' => true, 'headingShift' => 1], 'source'],
            'captioned block under sourceLines in a claimed extension, parsed' => [
                ":::: tabs\n::: tab \"A\"\n{.c}\nText.\n^ Cap.\n:::\n::::\n",
                [...$tabs, 'sourceLines' => true],
                'parsed',
            ],
            'captioned block under sourceLines beside an include, parsed' => [
                "{{ part.crv }}\n\n{.c}\n```\nx\n```\n^ Cap.\n",
                ['sourceLines' => true],
                'parsed',
            ],
        ];
    }

    /**
     * @param string $source
     * @param array<string, mixed> $map
     * @param string $form
     */
    #[DataProvider('views')]
    public function testAChangedViewRendersOnReadonlyNodesAsTheEngineRendersIt(string $source, array $map, string $form): void
    {
        [$options, $host] = Opts::render($map);
        $parseOptions = Opts::of(Corpus::parseOptions($map));
        $input = match ($form) {
            'source' => $source,
            'parsed' => Carve::parse($source, $parseOptions),
            default => Carve::decodeTree(Carve::encodeTree(Carve::parse($source, $parseOptions)), $parseOptions),
        };
        $readonly = (new ReadonlyTransforms())->of($input, [self::append()], $options, $host);
        self::assertNotNull($readonly);
        $engine = Engine::renderWithDocumentTransforms(TypedSources::input($input), [self::append()], $options ?? [], $host);
        self::assertSame(self::encoded($engine), self::encoded($readonly));
        self::assertStringContainsString('<p>After.</p>', $readonly->html);
    }

    private static function append(): DocumentTransform
    {
        return new DocumentTransform(
            'append',
            static fn (Document $view): Document => $view->withChildren([...$view->children, new Paragraph([new Text('After.')])]),
        );
    }

    private static function encoded(RenderResult $result): string
    {
        return (string)json_encode([$result->html, $result->diagnostics, $result->suppressedDiagnostics]);
    }
}
