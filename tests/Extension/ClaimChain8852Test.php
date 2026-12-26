<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use Closure;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\EngineViewTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\ParentSlot;
use MarkupCarve\Carve\Node as EngineNode;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8852: a transform may keep the node it was given; the claim pass does not claim that node again.
 */
final class ClaimChain8852Test extends TestCase
{
    /**
     * @return array<string, array<int, \UnitEnum|string>>
     */
    public static function keptNodes(): array
    {
        $inline = InlineExtensionForm::Inline;

        return [
            'inline' => [$inline, "a :foo[b]\n", 'paragraph(a  o.x(foo(b)))'],
            'inline with attributes' => [$inline, "a :foo[b]{#i .k}\n", 'paragraph(a  o.x(foo(b)))'],
            'inline in a heading' => [$inline, "= a :foo[b]\n", 'heading(a  o.x(foo(b)))'],
            'nested inline' => [$inline, "a :foo[b :foo[c]]\n", 'paragraph(a  o.x(foo(b  o.x(foo(c)))))'],
            'leaf' => [BlockExtensionForm::Leaf, "::foo[b]\n", 'o.x(foo(b))'],
            'div' => [BlockExtensionForm::Div, "::: foo\nb\n:::\n", 'o.x(div(paragraph(b)))'],
            'nested div' => [BlockExtensionForm::Div, ":::: foo\n::: foo\nb\n:::\n::::\n", 'o.x(div(o.x(div(paragraph(b)))))'],
            'fence' => [BlockExtensionForm::Fence, "```foo\nb\n```\n", 'o.x(code_block())'],
        ];
    }

    #[DataProvider('keptNodes')]
    public function testAKeptNodeIsTheChild(
        BlockExtensionForm|InlineExtensionForm $form,
        string $source,
        string $expected,
    ): void {
        $this->assertClaimed($expected, [], $source, [self::keep('o.x', $form, 'foo')]);
    }

    public function testANodeWithTheSameContentAndOtherAttributesIsClaimed(): void
    {
        $extension = self::inline('o.x', 'foo', static fn (InlineExtension $node): array => $node->attrs instanceof Attributes
            ? [new InlineExtension([new Text('b')], 'foo')] : []);

        $this->assertClaimed('paragraph(a  o.x(o.x()))', [], "a :foo[b]{.k}\n", [$extension]);
    }

    public function testANodeWithTheSameSourceTextAndAnotherTreeIsClaimed(): void
    {
        $extension = self::inline('o.x', 'foo', static function (InlineExtension $node): array {
            $image = $node->children[0] ?? null;

            return $image instanceof Image && $image->decorative !== true
                ? [new InlineExtension([new Image(src: 'x', decorative: true)], 'foo')] : [];
        });

        $this->assertClaimed('paragraph(a  o.x(o.x()))', [], "a :foo[![](x)]\n", [$extension]);
    }

    public function testTwoExtensionsThatClaimEachOtherEnd(): void
    {
        $extensions = [
            self::inline('o.x', 'foo', static fn (): array => [new InlineExtension([], 'bar')]),
            self::inline('o.y', 'bar', static fn (): array => [new InlineExtension([new Text('b')], 'foo')]),
        ];

        $this->assertClaimed('paragraph(a  o.x(o.y(foo(b))))', [], "a :foo[b]\n", $extensions);
    }

    public function testATransformThatNeverEndsKeepsTheCoreNode(): void
    {
        $extensions = [
            self::grow('o.x', 'foo', 'bar'),
            self::grow('o.y', 'bar', 'foo'),
            self::keep('o.k', InlineExtensionForm::Inline, 'keep'),
        ];

        $this->assertClaimed('paragraph(a  foo(b)) paragraph(bar(c))', ['o.x', 'o.y'], "a :foo[b]\n\n:bar[c]\n", $extensions);
        $this->assertClaimed(
            'paragraph(a  o.k(keep(foo(b  o.k(keep(c))))))',
            ['o.x'],
            "a :keep[:foo[b :keep[c]]]\n",
            $extensions,
        );
    }

    public function testAChainThatEndsIsClaimedUpToTheNestingLimit(): void
    {
        $extension = self::inline('o.x', 'foo', static function (InlineExtension $node): array {
            $rest = $node->children[0] instanceof Text ? substr($node->children[0]->value, 1) : '';

            return $rest === '' ? [] : [new InlineExtension([new Text($rest)], 'foo')];
        });
        $tree = 'paragraph(a  ' . str_repeat('o.x(', 32) . str_repeat(')', 33);
        $this->assertClaimed($tree, [], 'a :foo[' . str_repeat('b', 32) . "]\n", [$extension]);
        $this->assertClaimed(
            'paragraph(a  foo(' . str_repeat('b', 33) . '))',
            ['o.x'],
            'a :foo[' . str_repeat('b', 33) . "]\n",
            [$extension],
        );
    }

    public function testAResultNestedTooDeepKeepsTheCoreNode(): void
    {
        $deep = static function (int $levels): ExtensionDefinition {
            $node = new Text('x');
            for ($level = 0; $level < $levels; $level++) {
                $node = new Strong([$node]);
            }

            return self::inline('o.x', 'foo', static fn (): array => [$node]);
        };
        $kept = Carve::parseWithDiagnostics("a :foo[b]\n", new Options(extensions: [$deep(300)]));
        $this->assertSame([], $kept->diagnostics);
        $refused = Carve::parseWithDiagnostics("a :foo[b]\n", new Options(extensions: [$deep(50000)]));
        $this->assertSame('paragraph(a  foo(b))', self::shape($refused->tree->children[0]));
        $this->assertSame(
            ['Invalid transform of o.x; the core source node was retained'],
            array_map(static fn (Diagnostic $entry): string => $entry->message, $refused->diagnostics),
        );
        // Each of the claims on the path is in the limit, and all of them together are not.
        $wrap = self::inline('o.x', 'foo', static function (InlineExtension $node): array {
            $inner = new InlineExtension([new Text('q'), ...$node->children], 'foo');
            for ($level = 0; $level < 1000; $level++) {
                $inner = new Strong([$inner]);
            }

            return [$inner];
        });
        $total = Carve::parseWithDiagnostics("a :foo[b]\n", new Options(extensions: [$wrap]));
        $this->assertCount(1, $total->diagnostics);
    }

    public function testTheSourceNodesBetweenBuiltNodesDoNotCount(): void
    {
        $extensions = [
            self::inline('o.x', 'foo', static fn (InlineExtension $node): array => [new InlineExtension($node->children, 'bar')]),
            self::inline('o.y', 'bar', static fn (InlineExtension $node): array => $node->children),
        ];
        $this->assertClaimed(
            'paragraph(a  ' . str_repeat('o.x(o.y(', 20) . 'b' . str_repeat('))', 20) . ')',
            [],
            'a ' . str_repeat(':foo[', 20) . 'b' . str_repeat(']', 20) . "\n",
            $extensions,
        );
    }

    public function testABuiltNodeWithThePositionOfASourceNodeCounts(): void
    {
        $extension = self::inline('o.x', 'foo', static function (InlineExtension $node): array {
            $first = $node->children[0];

            return [($first instanceof InlineExtension ? $first : $node)->withChildren([$node])];
        });
        $this->assertClaimed('paragraph(a  foo(foo(b)))', ['o.x', 'o.x'], "a :foo[:foo[b]]\n", [$extension]);
    }

    public function testABuiltNodeThatNamesAnotherFileEachTimeCounts(): void
    {
        $calls = 0;
        $out = self::inline('o.o', 'out', static fn (InlineExtension $node): array => $node->children);
        $extension = self::inline('o.x', 'foo', static function () use (&$calls): array {
            $calls++;

            return [new InlineExtension([new Text('b')], 'foo', pos: new Position(1, 1, 1, 1, 0, 0, 'f' . $calls))];
        });
        $tree = Carve::parse("a :out[:foo[b]]\n", new Options(extensions: [$out, $extension]));
        $this->assertSame('paragraph(a  o.o(foo(b)))', self::shape($tree->children[0]));
        $this->assertLessThan(100, $calls);
    }

    public function testARefusedPlaceIsReportedAfterAnEqualClaimFailed(): void
    {
        $slot = static function (Claim $claim): InlineExtension {
            $node = $claim->typedNode();
            assert($node instanceof InlineExtension);

            return new InlineExtension([], 'o.t', '1', fallback: [], slots: new NodeSlots(['s' => $node->children]));
        };
        $inline = InlineExtensionForm::Inline;
        $extensions = [
            new ExtensionDefinition('o.t', '1', matcher: new Matcher($inline, 'bar'), slots: ['s'], transform: $slot),
            new ExtensionDefinition(
                'o.p',
                '1',
                matcher: new Matcher($inline, 'foo'),
                parent: new ParentSlot('o.t', 's'),
                transform: self::grow('o.p', 'foo', 'grow')->transform,
            ),
            self::grow('o.g', 'grow', 'grow'),
            self::inline('o.z', 'baz', static fn (): array => [new InlineExtension([new Text('b')], 'foo')]),
        ];
        $read = new ExtensionDefinition('x.read', '1', documentTransform: new EngineViewTransform(
            static fn (EngineNode $tree): EngineNode => $tree,
        ));
        $refused = static fn (array $diagnostics): array => array_values(array_filter(
            array_map(static fn (mixed $entry): string => $entry instanceof Diagnostic ? $entry->message : '', $diagnostics),
            static fn (string $message): bool => str_contains($message, 'retained'),
        ));
        $expected = [
            'The extension o.p transform failed: its result is claimed again without end; the core source node was retained',
            'Invalid transform of o.p; the core source node was retained',
        ];
        foreach (["a :bar[:foo[b]]\n\nz :baz[z]\n", "a :bar[:foo[b] :baz[z]]\n"] as $source) {
            $typed = Carve::parseWithDiagnostics($source, new Options(extensions: $extensions));
            $this->assertSame($expected, $refused($typed->diagnostics));
            $engine = Carve::renderWithDiagnostics($source, new Options(extensions: [...$extensions, $read]));
            $this->assertSame($expected, $refused($engine->diagnostics));
        }
    }

    public function testANodeRefusedInOnePlaceIsReadWhereAClaimKeepsIt(): void
    {
        $inline = InlineExtensionForm::Inline;
        $twice = static function (Claim $claim): InlineExtension {
            $node = $claim->typedNode();
            assert($node instanceof InlineExtension);

            return new InlineExtension($node->children, 'o.o', '1', fallback: [], slots: new NodeSlots(['s' => $node->children]));
        };
        $keep = new ExtensionDefinition(
            'o.x',
            '1',
            matcher: new Matcher($inline, 'foo'),
            parent: new ParentSlot('o.o', 's'),
            transform: self::keep('o.x', $inline, 'foo')->transform,
        );
        $extensions = [
            new ExtensionDefinition('o.o', '1', matcher: new Matcher($inline, 'out'), slots: ['s'], transform: $twice),
            $keep,
            self::keep('o.k', $inline, 'keep'),
        ];
        $tree = Carve::parse("a :out[:foo[b :keep[c]]]\n", new Options(extensions: $extensions));
        $out = $tree->children[0]->children[1] ?? null;
        $this->assertInstanceOf(InlineExtension::class, $out);
        $this->assertSame('foo(b  o.k(keep(c)))', self::shape($out->children[0]));
        $this->assertSame('o.x(foo(b  o.k(keep(c))))', self::shape($out->slots->items['s'][0] ?? $out));
    }

    public function testARefusedNodeIsReadOnceWhereAnEarlierResultHoldsItToo(): void
    {
        $inline = InlineExtensionForm::Inline;
        $children = static function (Claim $claim): array {
            $node = $claim->typedNode();
            assert($node instanceof InlineExtension);

            return $node->children;
        };
        $calls = 0;
        $extensions = [
            self::inline('o.o', 'out', static fn (InlineExtension $node): array => [
                new InlineExtension($node->children, 'wrap'),
                ...$node->children,
            ]),
            new ExtensionDefinition('o.w', '1', matcher: new Matcher($inline, 'wrap'), slots: ['s'], transform: static fn (
                Claim $claim,
            ): InlineExtension => new InlineExtension([], 'o.w', '1', fallback: [], slots: new NodeSlots(['s' => $children($claim)]))),
            new ExtensionDefinition(
                'o.x',
                '1',
                matcher: new Matcher($inline, 'foo'),
                parent: new ParentSlot('o.w', 's'),
                transform: static fn (Claim $claim): InlineExtension => new InlineExtension($children($claim), 'o.x', '1', fallback: []),
            ),
            self::inline('o.b', 'bad', static function () use (&$calls): array {
                $calls++;

                return [];
            }),
        ];
        Carve::parse("a :out[:foo[b :bad[c]]]\n", new Options(extensions: $extensions));
        $this->assertSame(2, $calls);
    }

    public function testNestedEndlessClaimsCallTheirTransformsABoundedNumberOfTimes(): void
    {
        $calls = 0;
        $extension = self::inline('o.x', 'foo', static function (InlineExtension $node) use (&$calls): array {
            $calls++;

            return [...$node->children, new InlineExtension([new Text('q '), ...$node->children], 'foo')];
        });
        $source = 'a ' . str_repeat(':foo[', 6) . 'b' . str_repeat(']', 6) . "\n";
        $tree = Carve::parse($source, new Options(extensions: [$extension]));
        $this->assertSame('paragraph(a  ' . str_repeat('foo(', 6) . 'b' . str_repeat(')', 7), self::shape($tree->children[0]));
        $this->assertLessThan(1000, $calls);
    }

    public function testAFailedResultLeavesNoSlotBehind(): void
    {
        $slot = static fn (string $name, string $source, string $own, bool $endless): ExtensionDefinition => new ExtensionDefinition(
            $name,
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, $source),
            slots: $endless ? ['a', 'b'] : [$own],
            transform: static function (Claim $claim) use ($name, $own, $endless): InlineExtension {
                $node = $claim->typedNode();
                assert($node instanceof InlineExtension);
                $inner = $node->children[0];
                $slots = $endless && $inner instanceof InlineExtension
                    ? ['a' => [new InlineExtension([new Text('q')], 'grow')], 'b' => $inner->children] : [$own => $node->children];

                return new InlineExtension([], $name, '1', fallback: [], slots: new NodeSlots($slots));
            },
        );
        $child = new ExtensionDefinition(
            'o.b',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'baz'),
            transform: static fn (): InlineExtension => new InlineExtension([], 'o.b', '1', fallback: []),
            parent: new ParentSlot('o.z', 's'),
        );
        $extensions = [$slot('o.x', 'foo', 'a', true), $slot('o.z', 'bar', 's', false), $child, self::grow('o.g', 'grow', 'grow')];
        $result = Carve::parseWithDiagnostics("a :foo[:bar[:baz[y]]]\n", new Options(extensions: $extensions));
        $this->assertCount(1, $result->diagnostics);
        $this->assertCount(1, self::failures($result->diagnostics));
    }

    public function testANestOfTheSourceIsClaimedBelowTheLimit(): void
    {
        $source = 'b';
        for ($level = 0; $level < 70; $level++) {
            $run = str_repeat(':', 3 + $level);
            $source = $run . " foo\n" . $source . "\n" . $run;
        }
        $this->assertClaimed(
            str_repeat('o.x(div(', 70) . 'paragraph(b)' . str_repeat('))', 70),
            [],
            $source . "\n",
            [self::keep('o.x', BlockExtensionForm::Div, 'foo')],
        );
    }

    /**
     * Both claim passes give the tree and name the extensions that failed.
     *
     * @param string $expected
     * @param list<string> $failed
     * @param string $source
     * @param list<\MarkupCarve\Carve\Extension\ExtensionDefinition> $extensions
     */
    private function assertClaimed(string $expected, array $failed, string $source, array $extensions): void
    {
        $options = new Options(extensions: $extensions);
        $result = Carve::parseWithDiagnostics($source, $options);
        $this->assertSame($expected, implode(' ', array_map(self::shape(...), $result->tree->children)));
        $messages = array_map(static fn (string $name): string => 'The extension ' . $name
            . ' transform failed: its result is claimed again without end; the core source node was retained', $failed);
        $this->assertSame($messages, self::failures($result->diagnostics));

        $view = null;
        $read = new ExtensionDefinition('x.read', '1', documentTransform: new EngineViewTransform(
            static function (EngineNode $tree) use (&$view): EngineNode {
                $view = implode(' ', array_map(self::engineShape(...), $tree->children ?? []));

                return $tree;
            },
        ));
        $engine = Carve::renderWithDiagnostics($source, new Options(extensions: [...$extensions, $read]));
        $this->assertSame($expected, $view);
        $this->assertSame($messages, self::failures($engine->diagnostics));
    }

    private static function engineShape(EngineNode $node): string
    {
        if ($node->type === 'text') {
            return is_string($node->f['value'] ?? null) ? $node->f['value'] : '';
        }
        $name = is_string($node->f['name'] ?? null) ? $node->f['name'] : $node->type;

        return $name . '(' . implode(' ', array_map(self::engineShape(...), $node->children ?? [])) . ')';
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return list<string>
     */
    private static function failures(array $diagnostics): array
    {
        return array_values(array_map(
            static fn (Diagnostic $entry): string => $entry->message,
            array_filter($diagnostics, static fn (Diagnostic $entry): bool => $entry->code->value === 'extension-transform-failed'),
        ));
    }

    private static function shape(BlockContent|InlineContent|Node $node): string
    {
        assert($node instanceof Node);
        if ($node instanceof Text) {
            return $node->value;
        }
        $name = property_exists($node, 'name') && is_string($node->name) ? $node->name : $node->type()->value;
        $children = property_exists($node, 'children') && is_array($node->children) ? $node->children : [];

        return $name . '(' . implode(' ', array_map(self::shape(...), $children)) . ')';
    }

    private static function keep(string $name, BlockExtensionForm|InlineExtensionForm $form, string $source): ExtensionDefinition
    {
        return new ExtensionDefinition(
            $name,
            '1',
            matcher: new Matcher($form, $source),
            transform: static function (Claim $claim) use ($name): BlockExtension|InlineExtension {
                $node = $claim->typedNode();
                if ($node instanceof InlineExtension) {
                    return new InlineExtension([$node], $name, '1', fallback: []);
                }
                assert($node instanceof BlockContent);

                return new BlockExtension([$node], $name, [], '1');
            },
        );
    }

    /**
     * @param string $name
     * @param string $source
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\InlineExtension): array<\MarkupCarve\Carve\Ast\InlineContent> $children
     */
    private static function inline(string $name, string $source, Closure $children): ExtensionDefinition
    {
        return new ExtensionDefinition(
            $name,
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, $source),
            transform: static function (Claim $claim) use ($name, $children): InlineExtension {
                $node = $claim->typedNode();
                assert($node instanceof InlineExtension);

                return new InlineExtension($children($node), $name, '1', fallback: []);
            },
        );
    }

    /**
     * Gives a node named `$next` that holds one text more than the claimed one.
     */
    private static function grow(string $name, string $source, string $next): ExtensionDefinition
    {
        return self::inline(
            $name,
            $source,
            static fn (InlineExtension $node): array => [new InlineExtension([new Text('q'), ...$node->children], $next)],
        );
    }
}
