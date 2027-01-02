<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6658 (C1b-inc): section and line includes whose file holds findings or repeats a definition key take the
 * typed parse (C2-N-020, C2-N-025, C2-N-053, C2-N-063).
 */
final class TypedSectionFindingsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, list<array{string, string|null, int, int, string|null}>}>
     */
    public static function shapes(): iterable
    {
        $unclosed = "{#intro}\n# Intro\n\nbody\n\n``` js\nopen\n";

        yield 'a finding inside the section' => [
            "{{ a.crv #intro }}\n",
            $unclosed,
            [['unclosed-code-fence', '/children/0/children/2', 24, 35, 'a.crv']],
        ];

        yield 'a finding outside the section is not reported' => [
            "{{ a.crv #intro }}\n",
            "{#intro}\n# Intro\n\nbody\n\n# Other\n\n``` js\nopen\n",
            [],
        ];

        yield 'a finding in a definition the section appends' => [
            "{{ a.crv #intro }}\n",
            "{#intro}\n# Intro\n\nbody\n\n# Other\n\n[^n]: {#q}\n    ``` js\n    open\n",
            [['unclosed-code-fence', '/children/0/children/2/children/0', 39, 63, 'a.crv']],
        ];

        yield 'a comment in a line block of the section' => [
            "{{ a.crv #intro }}\n",
            "{#intro}\n# Intro\n\n::: |\na\n%%%\nc\n:::\n",
            [['unclosed-comment-fence', '/children/0/children/1/children/1', 26, 31, 'a.crv']],
        ];

        yield 'a comment in a line block outside the section' => [
            "{{ a.crv #intro }}\n",
            "{#intro}\n# Intro\n\n# Other\n\n::: |\na\n%%%\nc\n:::\n",
            [],
        ];

        yield 'a file whose section is missing reports only the failed lookup' => [
            "{{ a.crv #zz }}\n",
            $unclosed,
            [['include-section', '/children/0', 0, 15, null]],
        ];

        foreach (['a code fence' => '```', 'a div' => '::: x', 'a comment' => '%%%', 'frontmatter' => "---\na: b"] as $block => $open) {
            yield "a missing section in a file with {$block} left open" => [
                "{{ a.crv #i }}\n",
                $open,
                [['include-section', '/children/0', 0, 14, null]],
            ];
        }

        yield 'a repeated link key in the section' => [
            "{{ a.crv #intro }}\n",
            "{#intro}\n# Intro\n\nsee [x][k]\n\n[k]: /a\n\n[k]: /b\n\n# Other\n",
            [['duplicate-link-reference-definition', '/children/0/children/3', 39, 46, 'a.crv']],
        ];

        yield 'a definition before the section repeats one in it, in tree order' => [
            "{{ a.crv #intro }}\n",
            "[k]: /a\n\n{#intro}\n# Intro\n\nsee [x][k]\n\n[k]: /b\n",
            [['duplicate-link-reference-definition', '/children/0/children/3', 0, 7, 'a.crv']],
        ];

        yield 'a repeated footnote key in the section' => [
            "{{ a.crv #intro }}\n",
            "{#intro}\n# Intro\n\ntext[^n]\n\n[^n]: one\n\n[^n]: two\n",
            [['duplicate-footnote-definition', '/children/0/children/3', 39, 44, 'a.crv']],
        ];

        yield 'an outside definition repeats a selected one' => [
            "{{ a.crv @lines:5-9 }}\n",
            "[k]: /a\n\n{#intro}\n# Intro\n\nsee [x][k]\n\n[k]: /b\n",
            [['duplicate-link-reference-definition', '/children/0/children/2', 0, 7, 'a.crv']],
        ];

        yield 'an outside abbreviation repeats a selected one' => [
            "{{ a.crv @lines:3-5 }}\n",
            "*[HTML]: one\n\nHTML here\n\n*[HTML]: two\n",
            [['duplicate-abbreviation-definition', '/children/0/children/2', 0, 12, 'a.crv']],
        ];
    }

    /**
     * @param string $source
     * @param string $file
     * @param list<array{string, string|null, int, int, string|null}> $expected
     */
    #[DataProvider('shapes')]
    public function testTheTypedParseReportsTheFile(string $source, string $file, array $expected): void
    {
        $parse = new TypedParse((new OptionsConverter(self::options($file)))->toInternalFor(['parse', 'resolve']));

        self::assertTrue($parse->takes($source));
        foreach ([true, false] as $positions) {
            $diagnostics = $parse->parse($source, $positions)->diagnostics;
            self::assertSame($expected, array_map(self::row(...), $diagnostics));
        }
    }

    /**
     * @return array{string, string|null, int, int, string|null}
     */
    private static function row(Diagnostic $diagnostic): array
    {
        return [
            $diagnostic->code->value,
            $diagnostic->path,
            $diagnostic->range->startOffset ?? -1,
            $diagnostic->range->endOffset ?? -1,
            $diagnostic->file,
        ];
    }

    private static function options(string $file): Options
    {
        return new Options(includes: new Includes(
            resolver: static fn (IncludeRequest $request): IncludeResponse => $request->path === 'a.crv'
                ? new IncludeResponse($file, 'a.crv')
                : new IncludeResponse(failure: IncludeFailure::NotFound),
        ));
    }
}
