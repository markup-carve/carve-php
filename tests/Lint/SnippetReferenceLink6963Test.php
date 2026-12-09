<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\Spoiler;
use MarkupCarve\Carve\Generated\Option\Includes;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6963: reference links and images inside a snippet definition resolve where it is defined and are linted.
 */
final class SnippetReferenceLink6963Test extends TestCase
{
    /**
     * @return array<string, array{string, array<string, string>, array<array{string, string, int}>}>
     */
    public static function cases(): array
    {
        return [
            'unresolved link' => [
                "{\$s}: [x][r]\n\n{{ \$s }}\n",
                [], [['unresolved-reference-link', '', 6]],
            ],
            'definition used by the snippet' => [
                "{\$s}: [x][r]\n\n[r]: https://r.org\n\n{{ \$s }}\n",
                [], [],
            ],
            'unused snippet still uses its definition' => [
                "{\$s}: [x][r]\n\n[r]: https://r.org\n",
                [], [['unused-snippet', '', 1]],
            ],
            'unresolved image' => [
                "{\$s}: ![a][r]\n\n{{ \$s }}\n",
                [], [['unresolved-reference-link', '', 6]],
            ],
            'heading target' => [
                "{\$s}: [x][Title]\n\n# Title\n\n{{ \$s }}\n",
                [], [],
            ],
            'case-only label' => [
                "{\$s}: [x][R]\n\n[r]: /r\n\n{{ \$s }}\n",
                [], [['unresolved-reference-link', '', 6], ['unused-link-reference-definition', '', 14]],
            ],
            'nested in emphasis' => [
                "{\$s}: *[x][r]*\n\n[r]: /r\n\n{{ \$s }}\n",
                [], [],
            ],
            'child definition is not visible to the parent snippet' => [
                "{\$s}: [x][r]\n\n{{ \$s }}\n\n{{ child.crv }}\n",
                ['child.crv' => "[r]: /c\n"],
                [['unresolved-reference-link', '', 6], ['unused-link-reference-definition', 'child.crv', 0]],
            ],
            // The rows count every reference of the document, a losing duplicate's included, as carve-js does.
            'losing duplicate uses its definition' => [
                "{\$s}: x\n\n{\$s}: [x][r]\n\n[r]: /r\n\n{{ \$s }}\n",
                [], [['duplicate-snippet', '', 10]],
            ],
            'losing duplicate with an undefined note' => [
                "{\$s}: x\n\n{\$s}: [^n]\n\n{{ \$s }}\n",
                [], [['duplicate-snippet', '', 10], ['unresolved-footnote', '', 15]],
            ],
            'snippet in a child uses the parent definition' => [
                "[r]: /p\n\n{{ child.crv }}\n",
                ['child.crv' => "{\$s}: [x][r]\n\n{{ \$s }}\n"], [],
            ],
        ];
    }

    /**
     * @param string $source
     * @param array<string, string> $files
     * @param array<array{string, string, int}> $expected
     */
    #[DataProvider('cases')]
    public function testSnippetReferenceLint(string $source, array $files, array $expected): void
    {
        $options = $files === [] ? [] : [
            'includes' => static fn (array $request): ?array => isset($files[$request['path']])
                ? ['text' => $files[$request['path']], 'id' => $request['path']] : null,
        ];
        $actual = array_map(
            static fn (Diagnostic $d): array => [$d->code, $d->file ?? '', $d->range->startOffset ?? -1],
            Carve::lint($source, Opts::of($options)),
        );
        usort($actual, static fn (array $a, array $b): int => [$a[1], $a[2]] <=> [$b[1], $b[2]]);

        self::assertSame($expected, $actual);
    }

    public function testDefinitionReferencesResolveInTheAst(): void
    {
        $source = "{\$s}: [x][r] ![a][r] [^n]\n\n[r]: https://r.org\n\n[^n]: Note\n\n{{ \$s }}\n";
        $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($tree);
        $definition = $tree['children'][0] ?? null;
        self::assertIsArray($definition);
        self::assertSame('snippet_definition', $definition['type'] ?? null);
        $body = $definition['children'] ?? null;
        self::assertIsArray($body);
        [$link, , $image, , $note] = $body;
        self::assertIsArray($link);
        self::assertIsArray($image);
        self::assertIsArray($note);

        self::assertSame('https://r.org', $link['href'] ?? null);
        self::assertSame('https://r.org', $image['src'] ?? null);
        // C2-N-090: a note reference in a definition still takes no number.
        self::assertSame('footnote_ref', $note['type'] ?? null);
        self::assertArrayNotHasKey('number', $note);
    }

    /**
     * @return array<string, array{string, array<string, string>}>
     */
    public static function parseShapes(): array
    {
        return [
            'link and image' => ["{\$s}: [x][r] ![a][r] [^n]\n\n[r]: /r\n\n{{ \$s }}\n", []],
            'heading target' => ["{\$s}: [x][Title]\n\n# Title\n", []],
            'definition in a child' => ["[r]: /p\n\n{{ a.crv }}\n", ['a.crv' => "{\$s}: *[x][r]*\n\n{{ \$s }}\n"]],
            'child definition shadows' => ["[r]: /p\n\n{{ a.crv }}\n", ['a.crv' => "{\$s}: [x][r]\n\n[r]: /c\n"]],
        ];
    }

    /**
     * The typed parse resolves a definition's references as the engine parse does.
     *
     * @param string $source
     * @param array<string, string> $files
     */
    #[DataProvider('parseShapes')]
    public function testTypedParseMatchesTheEngineParse(string $source, array $files): void
    {
        $options = new Options(includes: new Includes(
            resolver: static fn (IncludeRequest $request): IncludeResponse => isset($files[$request->path])
                ? new IncludeResponse($files[$request->path], $request->path) : new IncludeResponse(failure: IncludeFailure::NotFound),
        ));
        $typed = Carve::parse($source, $options);
        $engine = Engine::parseWithDiagnostics($source, $options);

        self::assertSame(Carve::encodeTree(TypedSources::typed($engine->tree, $source)), Carve::encodeTree($typed));
        self::assertStringContainsString('"href":"', Carve::encodeTree($typed));
    }

    /**
     * A reference in an extension's fallback resolves too, whatever the extension renders, on both parses.
     */
    public function testExtensionFallbackReferenceResolves(): void
    {
        $source = "{\$s}: :spoiler[[x][r]]\n\n[r]: /r\n\n{{ \$s }}\n";
        $options = Opts::of(['extensions' => [Spoiler::bundle()]]);
        foreach ([Engine::toJson($source, $options), Carve::encodeTree(Carve::parse($source, $options))] as $json) {
            $tree = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($tree);

            self::assertSame('/r', $tree['children'][0]['children'][0]['fallback'][0]['href'] ?? null);
        }
    }
}
