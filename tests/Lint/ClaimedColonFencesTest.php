<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use function array_slice;
use function assert;
use function is_array;

/**
 * carve-php#8033: the colon fences are compared with the containers of the source, whatever a host extension makes of
 * the containers it claims.
 */
final class ClaimedColonFencesTest extends TestCase
{
    /**
     * @var list<string>
     */
    private const SHAPES = ['core', 'children and core', 'children', 'slot and core', 'slot and children', 'last child', 'nothing'];

    /**
     * @var list<list<string>>
     */
    private const CLAIMED = [['a'], ['b'], ['a', 'b'], ['note'], ['a', 'b', 'note']];

    /**
     * @return array<string, array{0: string, 1: list<array{int, int}>}>
     */
    public static function sources(): array
    {
        return [
            'a around b' => [":::: a\n::: b\nx\n:::\n::::", []],
            'note around b' => [":::: note\n::: b\nx\n:::\n::::", []],
            'a around note' => [":::: a\n::: note\nx\n:::\n::::", []],
            'a around a' => [":::: a\n::: a\nx\n:::\n::::", []],
            'three deep' => ["::::: a\n:::: b\n::: a\nx\n:::\n::::\n:::::", []],
            'three deep with a note' => ["::::: a\n:::: note\n::: b\nx\n:::\n::::\n:::::", []],
            'text around the inner container' => [":::: a\np\n\n::: b\nx\n:::\n\nq\n::::", []],
            'two inner containers' => [":::: a\n::: b\nx\n:::\n::: b\ny\n:::\n::::", []],
            'an anonymous container' => [":::: a\n:::\nx\n:::\n::::", []],
            'in a list item' => ["- i\n\n  :::: a\n  ::: b\n  x\n  :::\n  ::::", []],
            'in a quote' => ["> :::: a\n> ::: b\n> x\n> :::\n> ::::", []],
            'around a quote' => [":::: a\n> ::: b\n> x\n> :::\n\nq\n::::", []],
            'a colon run in code' => [":::: a\n```\n:::\n```\n\nq\n::::", []],
            'a short closer' => [":::: a\nx\n:::\ny\n::::", [[15, 19]]],
            'a short closer after an inner container' => [":::: a\n::: b\nx\n:::\ny\n:::\nz\n::::", [[27, 31]]],
            'a short closer three deep' => ["::::: note\n:::: a\n::: b\nx\n:::\ny\n:::\nz\n::::\n:::::", [[38, 42], [43, 48]]],
            'a short closer in a list item' => ["- i\n\n  :::: a\n  x\n  :::\n  y\n  ::::", [[30, 34]]],
            'a short closer in a quote' => ["> :::: a\n> x\n> :::\n> y\n> ::::", [[25, 29]]],
            'a short closer at the end' => [":::: a\nx\n:::", [[9, 12]]],
            'a long closer' => ["::: a\nx\n::::", [[8, 12]]],
            'no closer but a run in a comment' => [":::: a\nbody\n:::\n%%%\n:::\n%%%", [[12, 15]]],
            'no closer but a run in code' => [":::: a\nbody\n:::\n```\n:::\n```", [[12, 15]]],
            'no closer but a run in raw text' => [":::: a\nbody\n:::\n``` =html\n:::\n```", [[12, 15]]],
            'a run in a comment before the closer' => [":::: a\nbody\n:::\n%%%\n:::\n%%%\n:::\n::::", []],
            'no closer but a run in a lazy line' => [":::: a\n:::\n> q\n\nx\n> :::", [[7, 10]]],
            'a run in a lazy line' => [":::: a\n> :::\n  x\n> :::\n::::", []],
            'a closer of the outer container' => ["::: a\n:::: b\nx\n:::", [[15, 18]]],
        ];
    }

    /**
     * @param string $source
     * @param list<array{int, int}> $ranges The ranges reported without an extension.
     */
    #[DataProvider('sources')]
    public function testAnExtensionDoesNotChangeTheReportedRuns(string $source, array $ranges): void
    {
        $expected = $this->mismatches($source, new Options());
        $this->assertSame($ranges, array_column($expected, 0));
        foreach (self::SHAPES as $shape) {
            foreach (self::CLAIMED as $names) {
                $extensions = array_map(fn (string $name): ExtensionDefinition => $this->extension($name, $shape), $names);
                $options = new Options(extensions: $extensions);
                $this->assertSame($expected, $this->mismatches($source, $options), $shape . ' of ' . implode(', ', $names));
            }
        }
    }

    public function testAPreparedLintReadsTheContainersOfTheSource(): void
    {
        $options = new Options(extensions: [$this->extension('a', 'core')]);
        $this->assertSame([], Carve::lint(Carve::prepareLint(":::: a\n::: note\nx\n:::\n::::", $options)));
    }

    public function testAnAttributeLineBeforeTheCloserOfAClaimedContainerIsReported(): void
    {
        $source = ":::: a\n::: b\nx\n\n{.c}\n:::\n::::";
        $codes = static fn (Options $options): array => array_map(
            static fn (Diagnostic $entry): string => $entry->code->value,
            Carve::lint($source, $options),
        );
        $expected = $codes(new Options());
        $this->assertContains('unattached-block-attribute', $expected);
        $this->assertSame($expected, $codes(new Options(extensions: [$this->extension('a', 'core')])));
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function controls(): array
    {
        $rule = 'colon-fence-length-mismatch';
        $id = 'carve-lint-';

        return [
            'next line' => [":::: a\n::: b\nx\n%% {$id}disable-next-line {$rule}\n::::\n::::", []],
            'next line without a rule' => [":::: a\n::: b\nx\n%% {$id}disable-next-line\n::::\n::::", []],
            'next line of another rule' => [":::: a\n::: b\nx\n%% {$id}disable-next-line duplicate-id\n::::\n::::", [$rule]],
            'the line itself' => [":::: a\n%% {$id}disable-line {$rule}\n::: b\nx\n::::\n::::", [$rule]],
            'the line of another finding' => [":::: a\n**b** %% {$id}disable-line\n::: b\nx\n::::\n::::", [$rule]],
            'the rest of the file' => [":::: a\n%% {$id}disable {$rule}\n::: b\nx\n::::\n::::", []],
            'the rest of the file without a rule' => [":::: a\n%% {$id}disable\n::: b\nx\n::::\n::::", []],
            'a range before the finding' => [
                ":::: a\n%% {$id}disable {$rule}\np\n\n%% {$id}enable {$rule}\n::: b\nx\n::::\n::::",
                [$rule],
            ],
            'a range after an enabled one' => [
                "%% {$id}disable {$rule}\n\n:::: a\n%% {$id}enable {$rule}\n::: b\nx\n::::\n::::",
                [$rule],
            ],
            'a comment outside the container' => ["%% {$id}disable {$rule}\n\n:::: a\n::: b\nx\n::::\n::::", []],
        ];
    }

    /**
     * @param string $source
     * @param list<string> $expected
     */
    #[DataProvider('controls')]
    public function testAControlCommentCountsOnceWhateverTheTransformKeeps(string $source, array $expected): void
    {
        $codes = static fn (Options $options): array => array_map(
            static fn (Diagnostic $entry): string => $entry->code->value,
            Carve::lint($source, $options),
        );
        $plain = $codes(new Options());
        $this->assertSame($expected, array_values(array_intersect($plain, ['colon-fence-length-mismatch'])));
        foreach (self::SHAPES as $shape) {
            foreach (self::CLAIMED as $names) {
                $extensions = array_map(fn (string $name): ExtensionDefinition => $this->extension($name, $shape), $names);
                $this->assertSame($plain, $codes(new Options(extensions: $extensions)), $shape . ' of ' . implode(', ', $names));
            }
        }
    }

    public function testAControlCommentInAClaimedInlineExtensionStays(): void
    {
        $extension = new ExtensionDefinition(
            'acme.x',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'x'),
            transform: static fn (Claim $claim): InlineExtension => new InlineExtension([], 'acme.x', '1', fallback: []),
        );
        $options = new Options(extensions: [$extension]);
        $this->assertSame([], Carve::lint(":x[a\n%% carve-lint-disable\nb]\n\n**c**", $options));
        $this->assertCount(1, Carve::lint(":x[a\nb]\n\n**c**", $options));
    }

    public function testALintLeavesNoCycles(): void
    {
        $source = ':::: a' . str_repeat("\n", 1000) . '::::';
        $options = new Options(extensions: [$this->extension('a', 'core')]);
        Carve::lint($source, $options);
        gc_collect_cycles();
        $collects = gc_enabled();
        gc_disable();
        try {
            $before = memory_get_usage();
            for ($i = 0; $i < 5; $i++) {
                Carve::lint($source, $options);
            }
            $kept = memory_get_usage() - $before;
        } finally {
            if ($collects) {
                gc_enable();
            }
        }
        // The linked line records of the source tree held 3.9 MB here.
        $this->assertLessThan(1024 * 1024, $kept);
    }

    /**
     * carve-php#8037: 100,000 blank lines ran out of the default 128 MB when the source tree had line records too.
     */
    public function testTheContainersOfTheSourceNeedNoSecondLineModel(): void
    {
        $options = new Options(extensions: Opts::standard('carve.details'));
        $peak = static function (string $name) use ($options): int {
            $source = '::: ' . $name . "\n" . str_repeat("\n", 20000) . ':::';
            gc_collect_cycles();
            $before = memory_get_usage();
            memory_reset_peak_usage();
            Carve::lint($source, $options);

            return memory_get_peak_usage() - $before;
        };
        $peak('details');
        $this->assertLessThan(1.05 * $peak('other'), $peak('details'));
    }

    public function testAControlCommentNeedsNoSecondLineModel(): void
    {
        $extension = new ExtensionDefinition(
            'acme.x',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'x'),
            transform: static fn (Claim $claim): InlineExtension => new InlineExtension([], 'acme.x', '1', fallback: []),
        );
        $options = new Options(extensions: [$extension]);
        $peak = static function (string $comment) use ($options): int {
            $source = $comment . "\n\n" . str_repeat(':x[' . str_repeat("a\n", 100) . "b]\n\n", 50);
            gc_collect_cycles();
            $before = memory_get_usage();
            memory_reset_peak_usage();
            Carve::lint($source, $options);

            return memory_get_peak_usage() - $before;
        };
        $peak('%% note');
        $this->assertLessThan(1.1 * $peak('%% note'), $peak('%% carve-lint-disable'));
    }

    public function testOnlyALintParseKeepsTheTreeOfTheSource(): void
    {
        $source = "::: a\n" . str_repeat("p\n\n", 5000) . ':::';
        $options = new Options(extensions: [$this->extension('a', 'nothing')]);
        Carve::parseWithLayout(":::a\n:::", $options);
        gc_collect_cycles();
        $before = memory_get_usage();
        $parsed = Carve::parseWithLayout($source, $options);
        gc_collect_cycles();
        // The paragraphs the transform dropped held 6 MB here.
        $this->assertLessThan(3 * 1024 * 1024, memory_get_usage() - $before);
        $this->assertNull(TypedSources::origin($parsed->tree)?->unclaimed);
        $prepared = Carve::prepareLint($source, $options);
        $this->assertNotNull(TypedSources::origin($prepared->document())?->unclaimed);
    }

    private function extension(string $name, string $shape): ExtensionDefinition
    {
        return new ExtensionDefinition(
            'acme.' . $name,
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, $name),
            transform: static function (Claim $claim) use ($name, $shape): BlockExtension {
                $core = $claim->typedNode();
                $children = $core->children ?? null;
                assert(is_array($children));
                [$content, $fallback, $slots] = match ($shape) {
                    'core' => [[], [$core], []],
                    'children and core' => [$children, [$core], []],
                    'children' => [$children, [], []],
                    'slot and core' => [[], [$core], ['body' => $children]],
                    'slot and children' => [[], $children, ['body' => $children]],
                    'last child' => [[], array_slice($children, -1), []],
                    default => [[], [], []],
                };

                return new BlockExtension($content, 'acme.' . $name, $fallback, '1', slots: $slots === [] ? null : new NodeSlots($slots));
            },
        );
    }

    /**
     * @return list<array{array{int|null, int|null}, string}>
     */
    private function mismatches(string $source, Options $options): array
    {
        $found = [];
        foreach (Carve::lint($source, $options) as $entry) {
            if ($entry->code->value === 'colon-fence-length-mismatch') {
                $found[] = [[$entry->range?->startOffset, $entry->range?->endOffset], $entry->message];
            }
        }

        return $found;
    }
}
