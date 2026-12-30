<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Options;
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
