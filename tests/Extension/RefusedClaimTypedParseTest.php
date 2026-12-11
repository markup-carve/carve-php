<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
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
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6658 (C1b final): a transform that gives no valid extension node keeps the claimed core node and reports
 * `extension-fallback-rendered` on the typed parse (C2-X-050), as the engine parse did.
 */
final class RefusedClaimTypedParseTest extends TestCase
{
    /**
     * @var string
     */
    private const REFUSED = 'Invalid transform of test.box; the core source node was retained';

    /**
     * @var string
     */
    private const DUPLICATE = 'Duplicate authored id "a": the first node in document order wins id lookup. Change one id.';

    public function testTheCoreNodeStaysAndTheParseReportsIt(): void
    {
        $options = self::options();
        $source = "- ::: box\n  in\n  :::\n";
        $parse = new TypedParse(
            (new OptionsConverter($options))->toInternalFor(['parse', 'resolve']),
            claimPositions: true,
            slotCopies: SlotCopies::Unresolved,
        );
        $result = $parse->parse($source, true);

        $list = $result->tree->children[0];
        self::assertInstanceOf(ListNode::class, $list);
        $item = $list->children[0];
        self::assertInstanceOf(ListItem::class, $item);
        self::assertInstanceOf(Div::class, $item->children[0]);
        self::assertSame(
            [['extension-fallback-rendered', '/children/0/children/0/children/0', 2, 20, self::REFUSED]],
            self::entries($result->diagnostics),
        );
    }

    public function testTheRefusalComesBeforeTheDuplicateIds(): void
    {
        $result = Carve::parseWithDiagnostics("{#a}\nx\n\n{#a}\n::: box\ninner\n:::\n", self::options());

        self::assertSame(
            [
                ['extension-fallback-rendered', '/children/1', 8, 30, self::REFUSED],
                ['duplicate-id', '/children/1', 9, 11, self::DUPLICATE],
            ],
            self::entries($result->diagnostics),
        );
    }

    public function testARefusalInsideAClaimedNodeNamesItsPlaceInTheSlot(): void
    {
        $options = new Options(extensions: [...self::options()->extensions, Name::Details]);
        $result = Carve::parseWithDiagnostics("::: details\n::: box\nin\n:::\n:::\n", $options);

        self::assertSame('/children/0/slots/body/0', $result->diagnostics[0]->path ?? null);
    }

    public function testARefusedNodeAClaimBelowItRebuiltKeepsItsPlace(): void
    {
        $good = new ExtensionDefinition(
            'test.good',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'good'),
            transform: static fn (Claim $claim): BlockExtension => new BlockExtension(
                [],
                'test.good',
                [new Paragraph([new Text('g')])],
                '1',
            ),
        );
        $options = new Options(extensions: [...self::options()->extensions, $good, Name::Details]);
        $result = Carve::parseWithDiagnostics("::: details\n:::: box\n::: good\nx\n:::\n::::\n:::\n", $options);

        self::assertSame('/children/0/slots/body/0', $result->diagnostics[0]->path ?? null);
    }

    public function testARebuiltRefusalInAFileIncludedTwiceNamesEachInclude(): void
    {
        $good = new ExtensionDefinition(
            'test.good',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'good'),
            transform: static fn (Claim $claim): BlockExtension => new BlockExtension(
                [],
                'test.good',
                [new Paragraph([new Text('g')])],
                '1',
            ),
        );
        $includes = new Includes(resolver: static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(
            ":::: box\n::: good\nx\n:::\n::::\n",
            $request->path,
        ));
        $options = new Options(extensions: [...self::options()->extensions, $good], includes: $includes);
        $entries = Carve::parseWithDiagnostics("{{ a.crv }}\n\n{{ a.crv }}\n", $options)->diagnostics;

        self::assertSame(['/children/0/children/0', '/children/1/children/0'], array_map(
            static fn (Diagnostic $entry): ?string => $entry->path,
            $entries,
        ));
        self::assertSame(13, $entries[1]->includedBy[0]->range->startOffset ?? null);
    }

    public function testARebuiltRefusalOfOnlyTheSecondCopyNamesThatCopy(): void
    {
        $calls = 0;
        $box = new ExtensionDefinition(
            'test.box',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'box'),
            transform: static function (Claim $claim) use (&$calls): BlockExtension {
                $calls++;

                return new BlockExtension([], $calls === 2 ? 'test.other' : 'test.box', [new Paragraph([new Text('f')])], '1');
            },
        );
        $good = new ExtensionDefinition(
            'test.good',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'good'),
            transform: static fn (Claim $claim): BlockExtension => new BlockExtension(
                [],
                'test.good',
                [new Paragraph([new Text('g')])],
                '1',
            ),
        );
        $includes = new Includes(resolver: static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(
            ":::: box\n::: good\nx\n:::\n::::\n",
            $request->path,
        ));
        $options = new Options(extensions: [$box, $good], includes: $includes);
        $entries = Carve::parseWithDiagnostics("{{ a.crv }}\n\n{{ a.crv }}\n", $options)->diagnostics;

        self::assertSame(['/children/1/children/0'], array_map(static fn (Diagnostic $entry): ?string => $entry->path, $entries));
    }

    public function testRefusalsComeInDocumentOrder(): void
    {
        $source = ":::: box\n::: box\nkid\n:::\n::::\n\n::: box\nsib\n:::\n";
        $paths = array_map(
            static fn (Diagnostic $entry): ?string => $entry->path,
            Carve::parseWithDiagnostics($source, self::options())->diagnostics,
        );

        self::assertSame(['/children/0', '/children/0/children/0', '/children/1'], $paths);
    }

    public function testRefusalsInSlotsFollowTheSlotOrderTheTransformGives(): void
    {
        $multi = new ExtensionDefinition(
            'test.multi',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'multi'),
            transform: static function (Claim $claim): BlockExtension {
                $div = $claim->typedNode();
                self::assertInstanceOf(Div::class, $div);
                [$first, $second] = $div->children;
                self::assertInstanceOf(Div::class, $first);
                self::assertInstanceOf(Div::class, $second);

                return new BlockExtension([], 'test.multi', [new Paragraph([new Text('m')])], '1', slots: new NodeSlots([
                    'z' => [$first],
                    'a' => [$second],
                ]));
            },
            slots: ['z', 'a'],
        );
        $options = new Options(extensions: [...self::options()->extensions, $multi]);
        $source = "::::: multi\n::: box\none\n:::\n\n::: box\ntwo\n:::\n:::::\n";
        $paths = array_map(
            static fn (Diagnostic $entry): ?string => $entry->path,
            Carve::parseWithDiagnostics($source, $options)->diagnostics,
        );

        self::assertSame(['/children/0/slots/z/0', '/children/0/slots/a/0'], $paths);
    }

    public function testARefusalInAnIncludedFileNamesTheFileAndTheIncludeSite(): void
    {
        $includes = new Includes(resolver: static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(
            "intro\n\n::: box\nin\n:::\n",
            $request->path,
        ));
        $options = new Options(extensions: self::options()->extensions, includes: $includes);
        $entry = Carve::parseWithDiagnostics("{{ a.crv }}\n", $options)->diagnostics[0] ?? null;

        self::assertNotNull($entry);
        self::assertSame('a.crv', $entry->file);
        $site = $entry->includedBy[0] ?? null;
        self::assertNotNull($site);
        self::assertSame([0, 11], [$site->range?->startOffset, $site->range?->endOffset]);
    }

    private static function options(): Options
    {
        return new Options(extensions: [
            new ExtensionDefinition(
                'test.box',
                '1',
                matcher: new Matcher(BlockExtensionForm::Div, 'box'),
                transform: static fn (Claim $claim): BlockExtension => new BlockExtension(
                    [],
                    'test.other',
                    [new Paragraph([new Text('f')])],
                    '1',
                ),
            ),
        ]);
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return list<array{0: string, 1: string|null, 2: int|null, 3: int|null, 4: string}>
     */
    private static function entries(array $diagnostics): array
    {
        return array_values(array_map(
            static fn (Diagnostic $d): array => [$d->code->value, $d->path, $d->range?->startOffset, $d->range?->endOffset, $d->message],
            $diagnostics,
        ));
    }
}
