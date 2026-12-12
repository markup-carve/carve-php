<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DiffEngineFallbackBatchTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string, array<string, string>}>
     */
    public static function wholeItems(): array
    {
        $source = file_get_contents(__DIR__ . '/diff-render-7966.json');
        self::assertIsString($source);
        $cases = json_decode($source, true, 512, JSON_THROW_ON_ERROR)['cases'];
        $out = [];
        foreach ($cases as $case) {
            $out[$case['id']] = [$case['before'], $case['after'], $case['expected']['html'], $case['options'] ?? []];
        }

        return $out;
    }

    /**
     * @param string $before
     * @param string $after
     * @param string $expected
     * @param array<string, string> $options
     */
    #[DataProvider('wholeItems')]
    public function testWholeItemCasesOnEnginePath(string $before, string $after, string $expected, array $options): void
    {
        self::assertSame($expected, self::engine($before, $after, $options));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function profileBlocks(): array
    {
        return [
            'admonition' => ["x\n", "::: note \"t\"\nb\n:::\n"],
            'reverse' => ["::: note \"t\"\nb\n:::\n", "x\n"],
            'neighbor' => ["x\n", "::: note \"t\"\nb\n:::\n\ny\n"],
            'quote' => ["> x\n", "> ::: note \"t\"\n> b\n> :::\n"],
            'list' => ["- x\n", "- ::: note \"t\"\n  b\n  :::\n"],
            'description' => [":: t\n: x\n", ":: t\n: ::: note \"t\"\n  b\n  :::\n"],
            'task name' => ["- [ ] a\n", "- [ ] a\n\n  ::: note \"t\"\n  b\n  :::\n"],
            'unchanged task' => ["- [ ] old\n\n  ```\n  x\n  ```\n", "- [ ] old\n\n  ```\n  x\n  ```\n\nadded\n"],
            'table' => ["a\n", "|= H |\n| X |\n"],
            'code' => ["a\n", "```\ncode\n```\n"],
            'caption' => ["a\n", "x\n^ cap\n"],
            'quoted table break' => ["> x\n", "> |= H |\n> | X |\n"],
            'invisible footnote' => ["x\n", "x\n\n[^a]: Hidden note\n"],
            'cross reference' => ["= Long title\n\nx\n", "= Long title\n\n::: note \"t\"\n</#Long-title>\n:::\n"],
            'reference link' => ["a [x][r]\n\n[r]: https://a.test\n", "b [x][r]\n\n[r]: https://a.test\n"],
            'task paragraph' => ["- [ ] a\n", "- [ ] a\n\n  b\n"],
            'nested task' => ["> - [ ] a\n", "> - [ ] a\n>\n>   ::: note \"t\"\n>   b\n>   :::\n>\n>   c\n"],
            'inserted nested task' => ["- x\n", "- x\n- y\n  - [ ] a\n\n    ::: note \"t\"\n    b\n    :::\n"],
        ];
    }

    #[DataProvider('profileBlocks')]
    public function testProfileFormMatchesReadonlyDiff(string $before, string $after): void
    {
        foreach ([RenderProfile::Comment, RenderProfile::Minimal] as $profile) {
            $old = Carve::parse($before);
            $next = Carve::parse($after);
            self::assertSame(
                Carve::renderDiff($old, $next, new Options(profile: $profile)),
                self::engine($before, $after, ['profile' => $profile->value]),
            );
        }
    }

    public function testProfileReproduction(): void
    {
        self::assertSame(
            '<p><del class="carve-diff">x</del><ins class="carve-diff">t b</ins></p>',
            self::engine("x\n", "::: note \"t\"\nb\n:::\n", ['profile' => 'comment']),
        );
    }

    public function testInsertedNestedTaskKeepsAuthoredAccessibleName(): void
    {
        $after = "- x\n- y\n  - [ ] a\n\n    ::: note \"t\"\n    b\n    :::\n";
        $diff = self::engine("- x\n", $after, ['profile' => 'comment']);

        self::assertStringContainsString('aria-label="a"', $diff);
        self::assertStringNotContainsString('aria-label="a t b"', $diff);
    }

    public function testProfileDiffAcceptsExtensionOptions(): void
    {
        $old = TypedSources::internal(Carve::parse("x\n"));
        $next = TypedSources::internal(Carve::parse("::: note \"t\"\nb\n:::\n"));

        self::assertSame(
            Engine::renderDiff($old, $next, ['profile' => 'comment']),
            Engine::renderDiff($old, $next, ['profile' => 'comment', 'extensions' => []]),
        );
    }

    public function testAnUnchangedMultiblockDescriptionKeepsItsIndent(): void
    {
        $before = ":: old\n: d\n\n  ```\n  x\n  ```\n";
        $after = ":: new\n: d\n\n  ```\n  x\n  ```\n";

        self::assertSame(Carve::renderDiff(Carve::parse($before), Carve::parse($after)), self::engine($before, $after, []));
    }

    public function testTaskNameWithoutSourcePositions(): void
    {
        $before = self::withoutPositions("- [ ] a\n");
        $after = self::withoutPositions("- [ ] a\n\n  ::: note \"t\"\n  b\n  :::\n");
        $options = new Options(profile: RenderProfile::Comment);

        self::assertSame(
            Carve::renderDiff($before, $after, $options),
            Engine::renderDiff(TypedSources::internal($before), TypedSources::internal($after), ['profile' => 'comment']),
        );
    }

    public function testRepeatedPositionlessTasksKeepDifferentNames(): void
    {
        $source = "- [ ] a\n- [ ] a\n\n  tail\n\n  ```\n  x\n  ```\n";
        $before = self::withoutPositions($source);
        $after = self::withoutPositions($source . "\nadded\n");
        $options = new Options(profile: RenderProfile::Minimal);

        self::assertSame(
            Carve::renderDiff($before, $after, $options),
            Engine::renderDiff(TypedSources::internal($before), TypedSources::internal($after), ['profile' => 'minimal']),
        );
    }

    private static function withoutPositions(string $source): Document
    {
        $json = preg_replace('/,"pos":\{[^}]*\}/', '', Carve::encodeTree(Carve::parse($source)));
        self::assertIsString($json);

        return Carve::decodeTree($json);
    }

    /**
     * @param string $before
     * @param string $after
     * @param array<string, string> $options
     */
    private static function engine(string $before, string $after, array $options): string
    {
        return Engine::renderDiff(
            TypedSources::internal(Carve::parse($before)),
            TypedSources::internal(Carve::parse($after)),
            $options,
        );
    }
}
