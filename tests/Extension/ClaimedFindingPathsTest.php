<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\SlotCopies;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6658 (C1b final): a parse whose findings sit next to, on or inside a claimed node takes the typed parse,
 * and each finding names the node where the claim pass put it.
 */
final class ClaimedFindingPathsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Extension\Name, 2: list<array{0: string, 1: ?string, 2: int,
     *   3: int}>}>
     */
    public static function findings(): array
    {
        return [
            'a duplicate id on a claimed captioned fence' => [
                "{#a}\nPara\n\n{#a}\n``` math\ny\n```\n^ cap\n",
                Name::MathBlock,
                [['duplicate-id', '/children/1', 12, 14]],
            ],
            'a duplicate id inside a claimed div' => [
                "::: details\n{#a}\nPara\n\n{#a}\nPara\n:::\n",
                Name::Details,
                [['duplicate-id', '/children/0/slots/body/1', 24, 26]],
            ],
            'a duplicate id in a tab of a claimed group' => [
                "{#a}\nPara\n\n::: tabs\n::: tab \"One\"\n{#a}\nfirst\n:::\n:::\n",
                Name::Tabs,
                [['duplicate-id', '/children/1/slots/tabs/0/slots/body/0', 35, 37]],
            ],
            'an unclosed claimed div' => [
                "::: spoiler\n{#a}\nsecret\n\n{#a}\nx\n",
                Name::Spoiler,
                [['unclosed-container-fence', '/children/0', 0, 31], ['duplicate-id', '/children/0/slots/body/1', 26, 28]],
            ],
            'further words on the opener of a claimed div' => [
                ":::details!\n:::",
                Name::Details,
                [['fence-title-syntax', '/children/0', 10, 11]],
            ],
            'further words on the opener of a claimed fence' => [
                "x\n\n``` math x\ny\n```\n",
                Name::MathBlock,
                [['fence-title-syntax', '/children/1', 12, 13]],
            ],
            'a claimed div in a claimed div' => [
                "{#a}\nx\n\n::: details\n::: details \"T\"\n{#a}\nin\n:::\n:::\n",
                Name::Details,
                [['duplicate-id', '/children/1/slots/body/0/slots/body/0', 37, 39]],
            ],
        ];
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Extension\Name $name
     * @param list<array{0: string, 1: string|null, 2: int, 3: int}> $expected
     */
    #[DataProvider('findings')]
    public function testTheTypedParseNamesTheClaimedNode(string $source, Name $name, array $expected): void
    {
        // The bundles register renderers, so resolution visits the slots (C2-X-032).
        $options = new Options(extensions: [$name]);
        $parse = new TypedParse(
            (new OptionsConverter($options))->toInternalFor(['parse', 'resolve']),
            claimPositions: true,
            slotCopies: SlotCopies::Unresolved,
        );

        self::assertSame($expected, self::entries($parse->parse($source, true)->diagnostics));
        self::assertSame($expected, self::entries(Carve::parseWithDiagnostics($source, $options)->diagnostics));
        self::assertSame($expected, self::entries(Carve::parseWithDiagnostics($source, $options, false)->diagnostics));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: list<array{0: string, 1: string|null}>}>
     */
    public static function hostTransforms(): array
    {
        return [
            // A transform without a renderer is resolved in its fallback (C2-X-032), where the engine finds the id.
            'the content in the fallback' => [
                'fallback',
                "{#a}\nx\n\n::: box\n{#a}\ny\n:::\n",
                [['duplicate-id', '/children/1/fallback/0']],
            ],
            'the content in both' => ['both', "{#a}\nx\n\n::: box\n{#a}\ny\n:::\n", [['duplicate-id', '/children/1/fallback/0']]],
            'the content in an unresolved slot' => ['slots', "{#a}\nx\n\n::: box\n{#a}\ny\n:::\n", []],
            'the first id in an unresolved slot' => ['slots', "::: box\n{#a}\ny\n:::\n\n{#a}\nz\n", []],
            'a lowered core inline extension in the fallback' => [
                'fallback',
                "{#a}\nx\n\n::: box\n:hi[y]{#a}\n:::\n",
                [['duplicate-id', '/children/1/fallback/0/children/0']],
            ],
            'reordered content' => ['reverse', "::: box\n{#a}\none\n\n{#a}\ntwo\n:::\n", [['duplicate-id', '/children/0/fallback/1']]],
            'content kept twice' => ['twice', "::: box\n{#s}\nsole\n:::\n", [['duplicate-id', '/children/0/fallback/1']]],
            'a rebuilt node keeping the id' => [
                'rebuilt',
                "{#a}\nx\n\n::: box\n{#a}\ny\n:::\n",
                [['duplicate-id', '/children/1/fallback/0']],
            ],
            'a parse finding below the claimed node' => [
                'both',
                "::: box\n``` js\nopen\n",
                [['unclosed-code-fence', null], ['unclosed-container-fence', '/children/0']],
            ],
        ];
    }

    /**
     * @param string $mode
     * @param string $source
     * @param list<array{0: string, 1: string|null}> $expected
     */
    #[DataProvider('hostTransforms')]
    public function testAHostTransformsFindingsFollowItsResolvedView(string $mode, string $source, array $expected): void
    {
        $definition = new ExtensionDefinition(
            'test.box',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'box'),
            transform: static function (Claim $claim) use ($mode): BlockExtension {
                $div = $claim->typedNode();
                self::assertInstanceOf(Div::class, $div);
                $body = [];
                foreach ($div->children as $child) {
                    if ($child instanceof Node) {
                        $body[] = $child;
                    }
                }
                $slots = new NodeSlots(['body' => $body]);

                return match ($mode) {
                    'fallback' => new BlockExtension([], 'test.box', $div->children, '1'),
                    'reverse' => new BlockExtension([], 'test.box', array_reverse($div->children), '1'),
                    'twice' => new BlockExtension([], 'test.box', [...$div->children, ...$div->children], '1'),
                    'rebuilt' => new BlockExtension([], 'test.box', array_map(self::rebuilt(...), $div->children), '1'),
                    'both' => new BlockExtension([], 'test.box', $div->children, '1', slots: $slots),
                    default => new BlockExtension([], 'test.box', [], '1', slots: $slots),
                };
            },
            slots: ['body'],
        );
        $entries = array_map(
            static fn (array $entry): array => [$entry[0], $entry[1]],
            self::entries(Carve::parseWithDiagnostics($source, new Options(extensions: [$definition]))->diagnostics),
        );

        self::assertSame($expected, $entries);
    }

    /**
     * C2-X-082: resolution visits the caption of a claimed fence, not the code block its fallback keeps.
     *
     * @return array<string, array{0: string, 1: list<array{0: string, 1: string|null}>}>
     */
    public static function claimedFences(): array
    {
        return [
            'the id only on the claimed fence' => ["{#a}\n``` tf\nx\n```\n^ cap\n", []],
            'an earlier id' => ["{#a}\ny\n\n{#a}\n``` tf\nx\n```\n^ cap\n", [['duplicate-id', '/children/1']]],
        ];
    }

    /**
     * @param string $source
     * @param list<array{0: string, 1: string|null}> $expected
     */
    #[DataProvider('claimedFences')]
    public function testAClaimedFenceKeptAsTheFallbackIsNotVisited(string $source, array $expected): void
    {
        $definition = new ExtensionDefinition(
            'test.fence',
            '1',
            matcher: new Matcher(BlockExtensionForm::Fence, 'tf'),
            transform: static fn (Claim $claim): BlockExtension => new BlockExtension([], 'test.fence', [self::block($claim)], '1'),
        );
        $entries = array_map(
            static fn (array $entry): array => [$entry[0], $entry[1]],
            self::entries(Carve::parseWithDiagnostics($source, new Options(extensions: [$definition]))->diagnostics),
        );

        self::assertSame($expected, $entries);
    }

    private static function block(Claim $claim): CodeBlock
    {
        $node = $claim->typedNode();
        self::assertInstanceOf(CodeBlock::class, $node);

        return $node;
    }

    private static function rebuilt(BlockContent $block): BlockContent
    {
        return $block instanceof Paragraph ? $block->withChildren($block->children) : $block;
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return list<array{0: string, 1: string|null, 2: int|null, 3: int|null}>
     */
    private static function entries(array $diagnostics): array
    {
        return array_values(array_map(
            static fn (Diagnostic $d): array => [$d->code->value, $d->path, $d->range?->startOffset, $d->range?->endOffset],
            $diagnostics,
        ));
    }
}
